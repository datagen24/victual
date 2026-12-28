#!/usr/bin/env bash
#
# Upgrades a v0.2.0-MVP database with this tree's bin/victual-migrate and requires the schema
# it ends with to be the schema a fresh install has (ADR-0060 decision 8). See README.md.
#
#   PGHOST=127.0.0.1 PGPORT=5432 PGUSER=postgres PGPASSWORD=... REHEARSAL_DISPOSABLE_SERVER=1 \
#     .devtools/pgsql/schema-rehearsal/rehearse.sh <v0.2.0-MVP tree> <out dir>
#
# <v0.2.0-MVP tree> is a checkout of that tag with `composer install` run in it. Only databases
# named rehearsal1157_* are created or dropped. Exit status 0 when every check passes.

set -euo pipefail

SOURCE=$(cd "${1:?v0.2.0-MVP tree}" && pwd)
OUT=$(mkdir -p "${2:?out dir}" && cd "$2" && pwd)
. "$(dirname "$0")/lib.sh"
VERIFY="$TARGET/.devtools/pgsql/upgrade-rehearsal/verify.py"
status=0

record_environment

# --- The source, at migration 288 ----------------------------------------------------------

SRC=rehearsal1157_source
fresh $SRC
php_at "$SOURCE" $SRC bin/victual-migrate --quiet
php_at "$SOURCE" $SRC "$TARGET/.devtools/pgsql/upgrade-rehearsal/generate.php" --app="$SOURCE" --manifest="$OUT/manifest.json"
log "source database: migration $(q $SRC 'SELECT max(migration) FROM migrations'), $(q $SRC 'SELECT count(*) FROM stock_log') stock_log rows, $(q $SRC 'SELECT count(*) FROM stock') stock rows, $(q $SRC 'SELECT count(*) FROM products') products"

# --- The upgrade, twice --------------------------------------------------------------------

UPGRADED=rehearsal1157_upgraded
copy_of $SRC $UPGRADED
snapshot $UPGRADED "$OUT/before.json"
start=$(now)
php_at "$TARGET" $UPGRADED bin/victual-migrate > "$OUT/migrate-upgrade.txt" 2>&1 || { cat "$OUT/migrate-upgrade.txt"; log "upgrade FAILED"; exit 1; }
log "upgrade: $(since "$start") s, now at migration $(q $UPGRADED 'SELECT max(migration) FROM migrations')"
snapshot $UPGRADED "$OUT/after.json"
php_at "$TARGET" $UPGRADED bin/victual-migrate > "$OUT/migrate-again.txt" 2>&1
snapshot $UPGRADED "$OUT/again.json"
for check in upgrade selftest; do
	if python3 "$VERIFY" $check "$OUT/manifest.json" "$OUT/before.json" "$OUT/after.json" "$OUT/again.json" > "$OUT/verify-$check.txt"; then
		log "verify.py $check: $(tail -1 "$OUT/verify-$check.txt")"
	else
		grep -E '^(FAIL|RESULT)' "$OUT/verify-$check.txt" | tail -40
		log "verify.py $check FAILED"
		status=1
	fi
done

# --- The fresh install, and the comparison ---------------------------------------------------

FRESH=rehearsal1157_fresh
fresh $FRESH
start=$(now)
php_at "$TARGET" $FRESH bin/victual-migrate > "$OUT/migrate-fresh.txt" 2>&1 || { cat "$OUT/migrate-fresh.txt"; log "fresh install FAILED"; exit 1; }
log "fresh install: $(since "$start") s, now at migration $(q $FRESH 'SELECT max(migration) FROM migrations')"

schema_dump $FRESH "$OUT/schema-fresh.sql"
schema_dump $UPGRADED "$OUT/schema-upgraded.sql"
if diff -u "$OUT/schema-fresh.sql" "$OUT/schema-upgraded.sql" > "$OUT/schema.diff"; then
	log "schema: a fresh install and the upgrade are identical, $(wc -l < "$OUT/schema-fresh.sql") lines"
else
	head -80 "$OUT/schema.diff"
	log "schema: a fresh install and the upgrade DIFFER"
	status=1
fi

# The comparison has to see a definition, an owner and a privilege, or a pass proves nothing.
# Each is changed inside the upgraded copy alone, and must be reported.
control() {
	local name=$1 sql=$2 db=rehearsal1157_control
	copy_of $UPGRADED $db
	q $db "$sql" > /dev/null
	schema_dump $db "$OUT/schema-control.sql"
	if cmp -s "$OUT/schema-fresh.sql" "$OUT/schema-control.sql"; then
		log "negative control NOT detected: $name"
		status=1
	else
		log "negative control detected: $name"
	fi
	dropdb $db
}
control 'a function body' "CREATE OR REPLACE FUNCTION public.label_current_import_epoch() RETURNS bigint LANGUAGE sql STABLE AS 'SELECT 1::bigint'"
control 'a view owner' "ALTER VIEW public.stock_current OWNER TO \"$PGUSER\""
control 'a function privilege' 'REVOKE EXECUTE ON FUNCTION public.victual_user_setting(text) FROM PUBLIC'

log "schema rehearsal $([ $status -eq 0 ] && echo PASSED || echo FAILED)"
exit $status
