#!/usr/bin/env bash
#
# Compares each "@alters" header above the cut-over with what the migration did (ADR-0060
# decision 5): installs <tree> into an empty database, and lists the tables whose columns,
# constraints, indexes or options differ before and after each migration.
#
#   check-alters.sh <tree> <out dir>
#
# The catalog is read by a rule on the migrations table, which the runner writes at the end of
# every migration, so the runner under test is the one a deployment runs.

set -euo pipefail

TREE=$(cd "${1:?tree}" && pwd)
OUT=$(mkdir -p "${2:?out dir}" && cd "$2" && pwd)
. "$(dirname "$0")/lib.sh"
DB=rehearsal1157_alters

fresh $DB
# A managed pass between batches can add a trigger constraint (ADR-0072). Exclude
# only those exact keys. Keep every table constraint, even one of the same name.
triggers=$(php -r '
	use Victual\Services\Database\Schema\ManagedObject;
	use Victual\Services\Database\Schema\ManagedSchema;
	require $argv[1] . "/packages/autoload.php";
	$objects = ManagedSchema::Load()->Objects(ManagedObject::TRIGGER);
	echo json_encode(array_keys(array_filter($objects, fn ($object) => $object->IsConstraintTrigger())), JSON_THROW_ON_ERROR);
' "$TREE")
psql -X -q -v ON_ERROR_STOP=1 -v triggers="$triggers" -d $DB <<'SQL'
CREATE SCHEMA alters_check;
CREATE TABLE alters_check.seen (migration integer, tablename text, shape text);
CREATE VIEW alters_check.shape AS
SELECT c.relname::text AS tablename, concat_ws(E'\n',
	(SELECT string_agg(format('%s %s %s %s %s', a.attname, format_type(a.atttypid, a.atttypmod), a.attcollation, a.attnotnull, pg_get_expr(d.adbin, d.adrelid)), E'\n' ORDER BY a.attnum)
		FROM pg_attribute a LEFT JOIN pg_attrdef d ON d.adrelid = a.attrelid AND d.adnum = a.attnum
		WHERE a.attrelid = c.oid AND a.attnum > 0 AND NOT a.attisdropped),
	(SELECT string_agg(conname || ' ' || pg_get_constraintdef(oid), E'\n' ORDER BY conname)
		FROM pg_constraint WHERE conrelid = c.oid
			AND NOT (contype = 't' AND :'triggers'::jsonb ? ('trigger:' || c.relname || '/' || conname))),
	(SELECT string_agg(pg_get_indexdef(indexrelid), E'\n' ORDER BY indexrelid::regclass::text) FROM pg_index WHERE indrelid = c.oid),
	c.reloptions::text, c.relrowsecurity::text, c.relacl::text) AS shape
FROM pg_class c WHERE c.relnamespace = 'public'::regnamespace AND c.relkind IN ('r', 'p');
SQL
MIGRATIONS="CREATE TABLE migrations (migration INTEGER NOT NULL PRIMARY KEY, execution_time_timestamp TIMESTAMPTZ DEFAULT (CURRENT_TIMESTAMP));"
q $DB "$MIGRATIONS ALTER TABLE migrations OWNER TO victual_migrate; GRANT SELECT, INSERT, UPDATE, DELETE ON migrations TO victual_app;
	GRANT USAGE ON SCHEMA alters_check TO victual_migrate; GRANT ALL ON alters_check.seen, alters_check.shape TO victual_migrate;
	CREATE RULE alters_check AS ON INSERT TO migrations WHERE NEW.migration >= 322 DO ALSO
		INSERT INTO alters_check.seen SELECT NEW.migration, tablename, shape FROM alters_check.shape" > /dev/null
php_at "$TREE" $DB bin/victual-migrate --quiet > "$OUT/migrate-alters.txt" 2>&1 || { cat "$OUT/migrate-alters.txt"; exit 1; }

q $DB "WITH steps AS (SELECT migration, lag(migration) OVER (ORDER BY migration) AS before FROM (SELECT DISTINCT migration FROM alters_check.seen) AS m)
	SELECT s.migration || ' ' || coalesce(n.tablename, o.tablename)
	FROM steps s
		CROSS JOIN LATERAL (SELECT * FROM alters_check.seen WHERE migration = s.migration) AS n
		FULL JOIN (SELECT s2.migration AS after, o.* FROM steps s2 JOIN alters_check.seen o ON o.migration = s2.before) AS o ON o.after = s.migration AND o.tablename = n.tablename
	WHERE s.before IS NOT NULL AND n.shape IS DISTINCT FROM o.shape
	UNION
	SELECT s.migration || ' ' || o.tablename FROM steps s JOIN alters_check.seen o ON o.migration = s.before
	WHERE NOT EXISTS (SELECT 1 FROM alters_check.seen n WHERE n.migration = s.migration AND n.tablename = o.tablename)
	ORDER BY 1" > "$OUT/alters-changed.txt"

php -r '
	require $argv[1] . "/packages/autoload.php";
	$problems = 0;
	$checked = [];
	foreach (array_filter(file($argv[2], FILE_IGNORE_NEW_LINES)) as $line)
	{
		[$number, $table] = explode(" ", $line);
		$file = current(glob(sprintf("%s/migrations/%04d.*", $argv[1], $number)));
		$declared = Victual\Services\Database\Schema\ReleaseRunner::DeclaredTables(file_get_contents($file));
		$checked[$number] = true;
		if ($declared !== ["*"] && !in_array($table, $declared, true))
		{
			echo basename($file), " changes the table ", $table, " and its \"@alters\" header does not name it\n";
			$problems++;
		}
	}
	echo "@alters: ", count($checked), " migration(s) above the cut-over changed a table, ", $problems, " undeclared\n";
	exit($problems === 0 ? 0 : 1);
' "$TREE" "$OUT/alters-changed.txt"
