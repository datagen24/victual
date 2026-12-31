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
control 'a function privilege' 'REVOKE EXECUTE ON FUNCTION public.victual_user_setting(text) FROM victual_app'

# --- Backup and restore, with the commands docs/manual/operator/backup-restore.md gives ----------

RESTORED=rehearsal1157_restored
PGPASSWORD=$MIGRATE_PASSWORD pg_dump -Fc --exclude-table-data=victual_auth.principal_context -U victual_migrate $UPGRADED > "$OUT/victual.dump"
fresh $RESTORED
# The api_keys trigger belongs to the table owner but needs an omitted
# auth_owner function. The migrator rebuilds both before the app starts.
pg_restore -l "$OUT/victual.dump" | grep -Ev ' DEFAULT ACL | victual_(auth|access|stock|household|catalog|labels|events)_owner$| TRIGGER public api_keys pin_service_key ' > "$OUT/restore-list.txt"
if PGPASSWORD=$MIGRATE_PASSWORD pg_restore --exit-on-error -L "$OUT/restore-list.txt" -U victual_migrate -d $RESTORED "$OUT/victual.dump"; then
	log 'restore: victual_migrate restored its own dump'
else
	log 'restore FAILED'
	status=1
fi
php_at "$TARGET" $RESTORED bin/victual-migrate > "$OUT/migrate-restored.txt" 2>&1 || { cat "$OUT/migrate-restored.txt"; status=1; }
schema_dump $RESTORED "$OUT/schema-restored.sql"
if diff -u "$OUT/schema-upgraded.sql" "$OUT/schema-restored.sql" > "$OUT/restored.diff"; then
	log 'restore: after one run of the migrator the schema, owners and privileges are the source'"'"'s'
else
	head -40 "$OUT/restored.diff"
	log 'restore: the schema DIFFERS from the source'
	status=1
fi
rm -f "$OUT/victual.dump"

# --- The runner's own record, the managed files' headers and the @alters headers ----------------

log "upgrade: $(grep '^mode:' "$OUT/migrate-upgrade.txt" || echo 'NO MODE LOGGED'); $(grep '^locks held' "$OUT/migrate-upgrade.txt" || true)"
files=$(find "$TARGET/db/pgsql/schema" -name '*.sql' | wc -l)
for db in $UPGRADED $FRESH; do
	recorded=$(q $db 'SELECT count(*) FROM schema_objects')
	if [ "$recorded" = "$files" ]; then log "$db: schema_objects records all $files files"; else log "$db: schema_objects records $recorded of $files files"; status=1; fi
done
if PGDATABASE=$FRESH php "$TARGET/.devtools/pgsql/check-schema-files.php" --database=$FRESH > "$OUT/check-files.txt"; then
	log "check-schema-files.php: $(head -1 "$OUT/check-files.txt")"
else
	cat "$OUT/check-files.txt"
	status=1
fi
if "$HERE/check-alters.sh" "$TARGET" "$OUT/alters" > "$OUT/alters.txt"; then log "$(cat "$OUT/alters.txt")"; else cat "$OUT/alters.txt"; status=1; fi

# The same check on a tree that has such migrations, first as declared and then with one wrong.
rm -rf "$OUT/alters-tree"
first=$("$HERE/next-release.sh" "$OUT/alters-tree")
if "$HERE/check-alters.sh" "$OUT/alters-tree" "$OUT/alters-next" > "$OUT/alters.txt"; then log "the invented next release: $(cat "$OUT/alters.txt")"; else cat "$OUT/alters.txt"; status=1; fi
sed -i 's/@alters stock$/@alters products/' "$OUT/alters-tree/migrations/$(printf %04d "$first").pgsql.sql"
if "$HERE/check-alters.sh" "$OUT/alters-tree" "$OUT/alters-next" > "$OUT/alters.txt"; then
	log 'negative control NOT detected: a wrong @alters header'
	status=1
else
	log "negative control detected: a wrong @alters header"
fi
rm -rf "$OUT/alters-tree"

log "schema rehearsal $([ $status -eq 0 ] && echo PASSED || echo FAILED)"
exit $status
