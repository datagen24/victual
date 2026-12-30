#!/usr/bin/env bash
#
# Verification 7 of docs/plans/18-mqtt-state-publication.md: does the snapshot assembler
# agree on SQLite and PostgreSQL?
#
#   .devtools/mqtt/engine-diff.sh
#
# Compare the PostgreSQL publisher projections with the frozen SQLite UI reads.
# Check the empty state on both engines before importing the opt-in fixture.
#
# What it does:
#
#   1. migrates a fresh SQLite database with bin/victual-migrate
#   2. seeds it with the fixture below, so both engines have identical data - including the
#      per-product opt-in flags, which is the part the ambient snapshot alone would not
#      exercise
#   3. migrates a fresh PostgreSQL database and copies the SQLite one into it with
#      bin/victual-db-import, the real migration command rather than a copier written for
#      this script
#   4. runs .devtools/mqtt/assemble.php against each and diffs the JSON
#
# The two payloads have to be byte-identical, not merely equivalent. PDO hands back strings
# from one engine where the other gives numbers, so the assembler has to have normalised
# every value it emits; a diff here is that normalisation missing, which would reach a
# subscriber as a state that changes type when the engine does.
#
# Connection settings come from the environment, with the same names the differential suite
# uses:
#
#   PGHOST, PGPORT, PGUSER, PGPASSWORD   PostgreSQL connection (libpq's own names), as a superuser
#   MQTTDIFF_PGSQL_DB                    database to build     (default victual_mqttdiff)
#   SUITE_SCRATCH                        where the throwaway SQLite database goes
#
# Exit codes: 0 when the payloads match, 1 when they differ or a step fails.

set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
SCRATCH="${SUITE_SCRATCH:-/tmp/victual-mqttdiff}"
PGDB="${MQTTDIFF_PGSQL_DB:-victual_mqttdiff}"

export PGHOST="${PGHOST:-127.0.0.1}"
export PGPORT="${PGPORT:-5432}"
export PGUSER="${PGUSER:-victual}"
export PGPASSWORD="${PGPASSWORD:-victual}"

# The roles run-tests.sh uses, and its migrated database, made here when this is run on its own.
export VICTUAL_ROOT="$ROOT" SUITE_SCRATCH="$SCRATCH"
. "$ROOT/.devtools/pgsql/suite-roles.sh"
suite_roles_use
mkdir -p "$SCRATCH"
[ -n "${SUITE_TEMPLATES_READY:-}" ] || { suite_roles_provision && build_migrated_template; }

SQLITE_DATA="$SCRATCH/mqtt-sqlite"
PGSQL_DATA="$SCRATCH/mqtt-pgsql"

rm -rf "$SQLITE_DATA" "$PGSQL_DATA"
mkdir -p "$SQLITE_DATA" "$PGSQL_DATA"

# The SQLite side has to name its engine, and be allowed to. ADR-0008's retirement made
# "pgsql" config-dist.php's default and stopped DB_DRIVER accepting "sqlite" at all, so a
# data directory with no config.php now produces an attempt to reach a PostgreSQL server -
# which is what this failed with, silently enough to look like a connection problem.
# DIFFTEST_SQLITE_RUNTIME is what permits the dialect; run-tests.sh exports it, and this
# script sets it too so it can still be run on its own.
export DIFFTEST_SQLITE_RUNTIME="${DIFFTEST_SQLITE_RUNTIME:-1}"

cat > "$SQLITE_DATA/config.php" <<'PHPCONF'
<?php
Setting('DB_DRIVER', 'sqlite');
PHPCONF

assert_empty_product_topics() {
	VICTUAL_DATAPATH="$1" php "$ROOT/.devtools/mqtt/assemble.php" | php -r '
		$payload = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
		if ($payload["per_product"] !== [] || $payload["orphaned_flags"] !== []) {
			fwrite(STDERR, "A fresh database published product topics or orphaned flags\n");
			exit(1);
		}
	'
}

echo "== SQLite: migrate =="
VICTUAL_DATAPATH="$SQLITE_DATA" php "$ROOT/bin/victual-migrate" --quiet

assert_empty_product_topics "$SQLITE_DATA"

echo "== SQLite: seed =="
php -r '
$db = new PDO("sqlite:" . $argv[1] . "/victual.db");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$sql = file_get_contents($argv[2]);
foreach (array_filter(array_map("trim", explode(";\n", $sql))) as $statement)
{
	if ($statement !== "") { $db->exec($statement); }
}
' "$SQLITE_DATA" "$ROOT/.devtools/mqtt/fixture.sql"

echo "== PostgreSQL: recreate $PGDB =="
migrated_database "$PGDB"

cat > "$PGSQL_DATA/config.php" <<PHPCONF
<?php
Setting('DB_DRIVER', 'pgsql');
Setting('DB_HOST', '$PGHOST');
Setting('DB_PORT', $PGPORT);
Setting('DB_NAME', '$PGDB');
Setting('DB_USER', getenv('PGUSER'));
Setting('DB_PASSWORD', getenv('PGPASSWORD'));
PHPCONF

assert_empty_product_topics "$PGSQL_DATA"

echo "== PostgreSQL: import =="
VICTUAL_DATAPATH="$PGSQL_DATA" as_migrate php "$ROOT/bin/victual-db-import" "$SQLITE_DATA/victual.db" --force > /dev/null

echo "== Assemble on both =="
VICTUAL_DATAPATH="$SQLITE_DATA" php "$ROOT/.devtools/mqtt/assemble.php" --pretty > "$SCRATCH/payload-sqlite.json"
VICTUAL_DATAPATH="$PGSQL_DATA" php "$ROOT/.devtools/mqtt/assemble.php" --pretty > "$SCRATCH/payload-pgsql.json"

if diff -u "$SCRATCH/payload-sqlite.json" "$SCRATCH/payload-pgsql.json"
then
	echo "MQTT PAYLOAD IDENTICAL ON BOTH ENGINES"
	echo "  $(wc -c < "$SCRATCH/payload-sqlite.json") bytes, $(grep -c . "$SCRATCH/payload-sqlite.json") lines"
	exit 0
fi

echo "MQTT PAYLOAD DIFFERS BETWEEN ENGINES (above: SQLite left, PostgreSQL right)"
exit 1
