#!/usr/bin/env bash
#
# Lists every view, function and trigger a fresh install has in schema public, with the
# migrations that defined it. inventory.txt is this script's output.
#
#   PGHOST=... PGPORT=... PGUSER=<superuser> PGPASSWORD=... REHEARSAL_DISPOSABLE_SERVER=1 \
#     .devtools/pgsql/schema-rehearsal/inventory.sh <out dir>            # prints the list
#     .devtools/pgsql/schema-rehearsal/inventory.sh <out dir> --check    # compares it
#
# The migrations are observed, not parsed: an event trigger records every definition while
# bin/victual-migrate runs. An object created by a PHP migration, by a file that one includes,
# or by dynamic SQL is therefore listed like any other. `baseline` means db/pgsql/baseline/.
# An asterisk marks a definition changed by ALTER, which a copied CREATE statement would lose.

set -euo pipefail

OUT=$(mkdir -p "${1:?out dir}" && cd "$1" && pwd)
. "$(dirname "$0")/lib.sh"
DB=rehearsal1157_inventory
fresh $DB
psql -X -q -v ON_ERROR_STOP=1 -d $DB <<-'SQL'
	CREATE SCHEMA inventory;
	CREATE TABLE inventory.seen (id bigserial PRIMARY KEY, classid oid, objid oid, tag text, migration bigint);
	CREATE FUNCTION inventory.record() RETURNS event_trigger LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
	BEGIN
		INSERT INTO inventory.seen (classid, objid, tag)
		SELECT classid, objid, command_tag FROM pg_event_trigger_ddl_commands()
		WHERE object_type IN ('view', 'function', 'trigger') AND command_tag NOT IN ('COMMENT', 'GRANT', 'REVOKE');
	END $$;
	CREATE EVENT TRIGGER inventory_record ON ddl_command_end EXECUTE FUNCTION inventory.record();
	-- A migration's own row is written after its statements, so it claims what came before it.
	CREATE FUNCTION inventory.claim() RETURNS trigger LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
	BEGIN
		UPDATE inventory.seen SET migration = NEW.migration WHERE migration IS NULL;
		RETURN NEW;
	END $$;
	CREATE FUNCTION inventory.watch() RETURNS event_trigger LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
	BEGIN
		IF to_regclass('public.migrations') IS NOT NULL
			AND NOT EXISTS (SELECT 1 FROM pg_trigger WHERE tgrelid = to_regclass('public.migrations') AND tgname = 'inventory_claim') THEN
			CREATE TRIGGER inventory_claim AFTER INSERT ON public.migrations FOR EACH ROW EXECUTE FUNCTION inventory.claim();
		END IF;
	END $$;
	CREATE EVENT TRIGGER inventory_watch ON ddl_command_end WHEN TAG IN ('CREATE TABLE') EXECUTE FUNCTION inventory.watch();
SQL
php_at "$TARGET" $DB bin/victual-migrate --quiet > "$OUT/migrate-inventory.txt" 2>&1 || { cat "$OUT/migrate-inventory.txt"; exit 1; }

q $DB "
	WITH object AS (
		SELECT 'function' AS kind, p.proname::text AS name, 'pg_proc'::regclass AS classid, p.oid AS objid
		FROM pg_proc p WHERE p.pronamespace = 'public'::regnamespace
			AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.classid = 'pg_proc'::regclass AND d.objid = p.oid AND d.deptype = 'e')
		UNION ALL
		SELECT 'view', c.relname, 'pg_class'::regclass, c.oid FROM pg_class c
		WHERE c.relnamespace = 'public'::regnamespace AND c.relkind = 'v'
		UNION ALL
		SELECT 'trigger', c.relname || '/' || t.tgname, 'pg_trigger'::regclass, t.oid
		FROM pg_trigger t JOIN pg_class c ON c.oid = t.tgrelid
		WHERE c.relnamespace = 'public'::regnamespace AND NOT t.tgisinternal AND t.tgname <> 'inventory_claim'
	)
	SELECT format('%s %s: %s', o.kind, o.name, coalesce((
		SELECT string_agg(source, ' ' ORDER BY first) FROM (
			SELECT CASE WHEN s.migration <= 255 THEN 'baseline' ELSE lpad(s.migration::text, 4, '0') END
				|| CASE WHEN bool_or(s.tag LIKE 'ALTER %') THEN '*' ELSE '' END AS source, min(s.id) AS first
			FROM inventory.seen s WHERE s.classid = o.classid AND s.objid = o.objid GROUP BY s.migration <= 255, CASE WHEN s.migration <= 255 THEN 255 ELSE s.migration END, CASE WHEN s.migration <= 255 THEN 'baseline' ELSE lpad(s.migration::text, 4, '0') END
		) sources), 'unknown'))
	FROM object o ORDER BY o.kind, o.name COLLATE \"C\"" > "$OUT/inventory.txt"
dropdb $DB

if [ "${2:-}" = --check ]; then
	diff -u "$HERE/inventory.txt" "$OUT/inventory.txt" || { log "inventory.txt is out of date"; exit 1; }
	log "inventory: $(cut -d' ' -f1 "$OUT/inventory.txt" | sort | uniq -c | awk '{printf "%s%s %ss", sep, $1, $2; sep = ", "}'), as recorded"
else
	cat "$OUT/inventory.txt"
fi
