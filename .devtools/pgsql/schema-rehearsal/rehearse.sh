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

# A separate prefix keeps these password and privilege checks away from the roles used by
# the application under test. lib.sh already requires a disposable PostgreSQL server.
check_publisher_provisioning() (
	local db="rehearsal1157_publisher_$$" prefix publisher output
	prefix="r1157_$(php -r 'echo bin2hex(random_bytes(8));')_"
	publisher="${prefix}Custom-Publisher"
	output=$(mktemp)
	local -a psql_admin=(psql -X -q -v ON_ERROR_STOP=1 -d "$db" -v db="$db" -v role_prefix="$prefix")
	createdb "$db"
	cleanup_publisher_test() {
		dropdb "$db"
		psql -X -q -v ON_ERROR_STOP=1 -d postgres -v prefix="$prefix" <<-'SQL'
			SELECT format('DROP ROLE %I', r.rolname)
			FROM unnest(ARRAY['app', 'migrate', 'auth_owner', 'access_owner', 'stock_owner', 'household_owner',
				'catalog_owner', 'labels_owner', 'events_owner', 'mqtt_publisher', 'Custom-Publisher']) AS fixture(purpose)
			JOIN pg_roles r ON r.rolname::text = :'prefix' || fixture.purpose \gexec
		SQL
		rm -f "$output"
	}
	trap cleanup_publisher_test EXIT
	run_roles() {
		"${psql_admin[@]}" "$@" -f "$TARGET/deploy/postgres/roles.sql" > "$output" 2>&1
	}
	refuse_roles() {
		if run_roles "$@"; then
			log "publisher provisioning should have refused $reason"
			exit 1
		fi
		if grep -Fq -- "$MQTT_PUBLISHER_PASSWORD" "$output"; then
			log 'publisher password in provisioning refusal'
			exit 1
		fi
		# A later failure in an unrelated statement must not satisfy this check.
		grep -qi 'publisher' "$output" || { log "missing publisher diagnostic for $reason"; exit 1; }
	}
	check_privilege_refusal() {
		local reason=$1 grant=$2 revoke=$3
		q "$db" "$grant" > /dev/null
		refuse_roles -v role_mqtt_publisher="$publisher"
		q "$db" "$revoke" > /dev/null
	}

	unset MQTT_PUBLISHER_PASSWORD
	run_roles
	[[ $(q "$db" "SELECT rolcanlogin AND rolpassword IS NULL FROM pg_authid WHERE rolname = '${prefix}mqtt_publisher'") == t ]] || {
		log 'the prefixed publisher login must exist without a password'
		exit 1
	}
	# The optional password must come from the environment. psql arguments are visible in ps.
	run_roles -v role_mqtt_publisher="$publisher" -v mqtt_publisher_password=ignored
	[[ $(q "$db" "SELECT rolpassword IS NULL FROM pg_authid WHERE rolname = '$publisher'") == t ]]
	export MQTT_PUBLISHER_PASSWORD='rehearsal-publisher-first'
	run_roles -v role_mqtt_publisher="$publisher"
	if grep -Fq "$MQTT_PUBLISHER_PASSWORD" "$output"; then log 'publisher password in psql output'; exit 1; fi
	[[ $(PGUSER="$publisher" PGPASSWORD="$MQTT_PUBLISHER_PASSWORD" q "$db" 'SELECT session_user') == "$publisher" ]]
	local verifier
	verifier=$(q "$db" "SELECT rolpassword FROM pg_authid WHERE rolname = '$publisher'")
	[[ -n "$verifier" ]]
	unset MQTT_PUBLISHER_PASSWORD
	run_roles -v role_mqtt_publisher="$publisher"
	[[ $(q "$db" "SELECT rolpassword FROM pg_authid WHERE rolname = '$publisher'") == "$verifier" ]]
	export MQTT_PUBLISHER_PASSWORD='rehearsal-publisher-rotated'
	run_roles -v role_mqtt_publisher="$publisher"
	if grep -Fq "$MQTT_PUBLISHER_PASSWORD" "$output"; then log 'rotated publisher password in psql output'; exit 1; fi
	[[ $(PGUSER="$publisher" PGPASSWORD="$MQTT_PUBLISHER_PASSWORD" q "$db" 'SELECT session_user') == "$publisher" ]]
	[[ $(q "$db" "SELECT rolpassword FROM pg_authid WHERE rolname = '$publisher'") != "$verifier" ]]
	unset MQTT_PUBLISHER_PASSWORD

	export MQTT_PUBLISHER_PASSWORD=rehearsal-publisher-refusal
	local reason='a name shared with the application role'
	refuse_roles -v role_mqtt_publisher="${prefix}app"
	reason='a role name PostgreSQL would truncate'
	refuse_roles -v role_mqtt_publisher="${prefix}$(printf '%064d' 0)"

	q "$db" 'CREATE SCHEMA probes; GRANT USAGE ON SCHEMA probes TO PUBLIC;
		CREATE TABLE probes.stock(price integer, quantity integer); CREATE SEQUENCE probes.ids;
		CREATE FUNCTION probes.counts() RETURNS integer LANGUAGE SQL AS $$SELECT 1$$;
		REVOKE EXECUTE ON FUNCTION probes.counts() FROM PUBLIC' > /dev/null
	check_privilege_refusal 'role membership' \
		"GRANT \"${prefix}catalog_owner\" TO \"$publisher\"" "REVOKE \"${prefix}catalog_owner\" FROM \"$publisher\""
	check_privilege_refusal 'schema creation' \
		"GRANT CREATE ON SCHEMA probes TO \"$publisher\"" "REVOKE CREATE ON SCHEMA probes FROM \"$publisher\""
	check_privilege_refusal 'a direct catalog grant' \
		"GRANT UPDATE ON pg_catalog.pg_available_extensions TO \"$publisher\"" \
		"REVOKE UPDATE ON pg_catalog.pg_available_extensions FROM \"$publisher\""
	check_privilege_refusal 'a catalog column grant through PUBLIC' \
		'GRANT UPDATE (comment) ON pg_catalog.pg_available_extensions TO PUBLIC' \
		'REVOKE UPDATE (comment) ON pg_catalog.pg_available_extensions FROM PUBLIC'
	check_privilege_refusal 'a restricted catalog function through PUBLIC' \
		'GRANT EXECUTE ON FUNCTION pg_catalog.pg_stat_reset() TO PUBLIC' \
		'REVOKE EXECUTE ON FUNCTION pg_catalog.pg_stat_reset() FROM PUBLIC'
	check_privilege_refusal 'a column read through PUBLIC' \
		'GRANT SELECT (price) ON probes.stock TO PUBLIC' 'REVOKE SELECT (price) ON probes.stock FROM PUBLIC'
	check_privilege_refusal 'a direct table privilege' \
		"GRANT DELETE ON probes.stock TO \"$publisher\"" "REVOKE DELETE ON probes.stock FROM \"$publisher\""
	check_privilege_refusal 'a sequence privilege' \
		'GRANT USAGE ON SEQUENCE probes.ids TO PUBLIC' 'REVOKE USAGE ON SEQUENCE probes.ids FROM PUBLIC'
	check_privilege_refusal 'an executable function' \
		'GRANT EXECUTE ON FUNCTION probes.counts() TO PUBLIC' 'REVOKE EXECUTE ON FUNCTION probes.counts() FROM PUBLIC'
	# The plpgsql extension exists on both supported majors. Attach a harmless SQL
	# function inside this disposable database to exercise extension-member ACLs.
	q "$db" 'CREATE FUNCTION probes.extension_probe() RETURNS integer LANGUAGE SQL AS $$SELECT 1$$;
		ALTER EXTENSION plpgsql ADD FUNCTION probes.extension_probe()' > /dev/null
	run_roles -v role_mqtt_publisher="$publisher"
	check_privilege_refusal 'a direct grant on an extension function' \
		"GRANT EXECUTE ON FUNCTION probes.extension_probe() TO \"$publisher\"" \
		"REVOKE EXECUTE ON FUNCTION probes.extension_probe() FROM \"$publisher\""
	q "$db" 'ALTER EXTENSION plpgsql DROP FUNCTION probes.extension_probe(); DROP FUNCTION probes.extension_probe()' > /dev/null
	# A familiar name alone must never let an extra object grant through.
	q "$db" 'CREATE VIEW public.mqtt_state_products AS SELECT 1 AS product_id;
		CREATE FUNCTION public.mqtt_state_due_counts(date,date) RETURNS integer LANGUAGE SQL AS $$SELECT 1$$;
		REVOKE EXECUTE ON FUNCTION public.mqtt_state_due_counts(date,date) FROM PUBLIC' > /dev/null
	check_privilege_refusal 'a publisher view owned by another role' \
		"GRANT SELECT ON public.mqtt_state_products TO \"$publisher\"" "REVOKE SELECT ON public.mqtt_state_products FROM \"$publisher\""
	check_privilege_refusal 'a publisher function owned by another role' \
		"GRANT EXECUTE ON FUNCTION public.mqtt_state_due_counts(date,date) TO \"$publisher\"" \
		"REVOKE EXECUTE ON FUNCTION public.mqtt_state_due_counts(date,date) FROM \"$publisher\""
	q "$db" "ALTER VIEW public.mqtt_state_products OWNER TO \"${prefix}migrate\";
		ALTER FUNCTION public.mqtt_state_due_counts(date,date) OWNER TO \"${prefix}migrate\";
		CREATE FUNCTION public.mqtt_state_due_counts(integer,date) RETURNS integer LANGUAGE SQL AS 'SELECT 1';
		REVOKE EXECUTE ON FUNCTION public.mqtt_state_due_counts(integer,date) FROM PUBLIC;
		ALTER FUNCTION public.mqtt_state_due_counts(integer,date) OWNER TO \"${prefix}migrate\"" > /dev/null
	check_privilege_refusal 'a same-named view in another schema' \
		"CREATE VIEW probes.mqtt_state_products AS SELECT 1 AS id; ALTER VIEW probes.mqtt_state_products OWNER TO \"${prefix}migrate\";
			GRANT SELECT ON probes.mqtt_state_products TO \"$publisher\"" 'DROP VIEW probes.mqtt_state_products'
	check_privilege_refusal 'a table with a projection name' \
		"CREATE TABLE public.mqtt_state_earliest (id integer); ALTER TABLE public.mqtt_state_earliest OWNER TO \"${prefix}migrate\";
			GRANT SELECT ON public.mqtt_state_earliest TO \"$publisher\"" 'DROP TABLE public.mqtt_state_earliest'
	check_privilege_refusal 'a publisher function running as its owner' \
		"ALTER FUNCTION public.mqtt_state_due_counts(date,date) SECURITY DEFINER;
			GRANT EXECUTE ON FUNCTION public.mqtt_state_due_counts(date,date) TO \"$publisher\"" \
		"REVOKE EXECUTE ON FUNCTION public.mqtt_state_due_counts(date,date) FROM \"$publisher\";
			ALTER FUNCTION public.mqtt_state_due_counts(date,date) SECURITY INVOKER"
	check_privilege_refusal 'a projection read through PUBLIC' \
		'GRANT SELECT ON public.mqtt_state_products TO PUBLIC' 'REVOKE SELECT ON public.mqtt_state_products FROM PUBLIC'
	check_privilege_refusal 'a grantable projection read' \
		"GRANT SELECT ON public.mqtt_state_products TO \"$publisher\" WITH GRANT OPTION" "REVOKE SELECT ON public.mqtt_state_products FROM \"$publisher\""
	check_privilege_refusal 'execution through PUBLIC' \
		'GRANT EXECUTE ON FUNCTION public.mqtt_state_due_counts(date,date) TO PUBLIC' \
		'REVOKE EXECUTE ON FUNCTION public.mqtt_state_due_counts(date,date) FROM PUBLIC'
	check_privilege_refusal 'grantable execution' \
		"GRANT EXECUTE ON FUNCTION public.mqtt_state_due_counts(date,date) TO \"$publisher\" WITH GRANT OPTION" \
		"REVOKE EXECUTE ON FUNCTION public.mqtt_state_due_counts(date,date) FROM \"$publisher\""
	check_privilege_refusal 'an overloaded publisher function' \
		"GRANT EXECUTE ON FUNCTION public.mqtt_state_due_counts(integer,date) TO \"$publisher\"" \
		"REVOKE EXECUTE ON FUNCTION public.mqtt_state_due_counts(integer,date) FROM \"$publisher\""
	check_privilege_refusal 'a default read on future tables' \
		"ALTER DEFAULT PRIVILEGES FOR ROLE \"${prefix}migrate\" IN SCHEMA public GRANT SELECT ON TABLES TO \"$publisher\"" \
		"ALTER DEFAULT PRIVILEGES FOR ROLE \"${prefix}migrate\" IN SCHEMA public REVOKE SELECT ON TABLES FROM \"$publisher\""
	check_privilege_refusal 'a global default grant to PUBLIC' \
		"ALTER DEFAULT PRIVILEGES FOR ROLE \"${prefix}migrate\" GRANT USAGE ON SEQUENCES TO PUBLIC" \
		"ALTER DEFAULT PRIVILEGES FOR ROLE \"${prefix}migrate\" REVOKE USAGE ON SEQUENCES FROM PUBLIC"
	check_privilege_refusal 'ownership' \
		"CREATE TYPE probes.publisher_type AS ENUM ('x'); ALTER TYPE probes.publisher_type OWNER TO \"$publisher\"" \
		'DROP TYPE probes.publisher_type'
	run_roles -v role_mqtt_publisher="$publisher"
	# Exercise the guard independently of the release migration in a database with
	# a custom publisher name. Each refusal adds one grant to an otherwise valid ACL.
	local ledger=public.mqtt_published_entities ids=public.mqtt_published_entities_id_seq
	local reader="\"$publisher\"" owner="\"${prefix}migrate\""
	refuse_grant() {
		local privilege=$1 object=$2 grantee=$3 option=${4:-}
		check_privilege_refusal "$privilege on $object to $grantee $option" \
			"GRANT $privilege ON $object TO $grantee $option" \
			"REVOKE $privilege ON $object FROM $grantee"
		grep -Fq 'mqtt_publisher has forbidden access:' "$output" || { log "missing ACL refusal for $privilege on $object"; exit 1; }
	}
	q "$db" "CREATE VIEW $ledger AS SELECT 1 AS id; ALTER VIEW $ledger OWNER TO $owner" > /dev/null
	refuse_grant SELECT "$ledger" "$reader"
	q "$db" "DROP VIEW $ledger;
		CREATE TABLE probes.mqtt_published_entities (object_id text); ALTER TABLE probes.mqtt_published_entities OWNER TO $owner" > /dev/null
	refuse_grant 'INSERT (object_id)' probes.mqtt_published_entities "$reader"
	q "$db" "CREATE TABLE $ledger (id integer NOT NULL, object_id text, payload_hash text)" > /dev/null
	refuse_grant DELETE "$ledger" "$reader"
	refuse_grant 'UPDATE (payload_hash)' "$ledger" "$reader"
	q "$db" "ALTER TABLE $ledger OWNER TO $owner; SET ROLE $owner;
		CREATE SEQUENCE $ids OWNED BY $ledger.id" > /dev/null
	refuse_grant USAGE "SEQUENCE $ids" "$reader"
	q "$db" "DROP SEQUENCE $ids;
		ALTER TABLE $ledger ADD COLUMN other_id integer GENERATED BY DEFAULT AS IDENTITY (SEQUENCE NAME $ids)" > /dev/null
	refuse_grant USAGE "SEQUENCE $ids" "$reader"
	q "$db" "ALTER TABLE $ledger DROP COLUMN other_id;
		ALTER TABLE $ledger ALTER COLUMN id ADD GENERATED BY DEFAULT AS IDENTITY" > /dev/null
	local privilege
	for privilege in INSERT UPDATE 'UPDATE (object_id)' 'INSERT (id)'; do
		refuse_grant "$privilege" "$ledger" "$reader"
	done
	refuse_grant SELECT "$ledger" PUBLIC
	refuse_grant DELETE "$ledger" "$reader" 'WITH GRANT OPTION'
	refuse_grant 'UPDATE (payload_hash)' "$ledger" PUBLIC
	refuse_grant 'INSERT (object_id)' "$ledger" "$reader" 'WITH GRANT OPTION'
	refuse_grant UPDATE "SEQUENCE $ids" "$reader"
	refuse_grant USAGE "SEQUENCE $ids" PUBLIC
	refuse_grant USAGE "SEQUENCE $ids" "$reader" 'WITH GRANT OPTION'

	q "$db" "GRANT SELECT, DELETE, INSERT (object_id, payload_hash), UPDATE (payload_hash) ON $ledger TO $reader;
		GRANT USAGE ON SEQUENCE $ids TO $reader" > /dev/null
	run_roles -v role_mqtt_publisher="$publisher" || {
		grep -F 'mqtt_publisher has forbidden access:' "$output" >&2 || true
		log 'publisher provisioning refused the ledger grants from ADR-0071'
		exit 1
	}
	# Change one part of the approved cleanup function or grant per fixture.
	local cleanup=mqtt_cleanup_orphaned_flag catalog_owner="\"${prefix}catalog_owner\""
	local signature="public.$cleanup(integer)" path='SET search_path = pg_catalog, pg_temp'
	local definer="SECURITY DEFINER $path"
	grant_cleanup() {
		local routine=$1 result=$2 attributes=$3 function_owner=$4 recipient=$5
		local declaration=${6:-$routine}
		q "$db" "CREATE FUNCTION $declaration RETURNS $result LANGUAGE plpgsql $attributes AS 'BEGIN NULL; END';
			REVOKE EXECUTE ON FUNCTION $routine FROM PUBLIC;
			ALTER FUNCTION $routine OWNER TO $function_owner;
			GRANT EXECUTE ON FUNCTION $routine TO $recipient" > /dev/null
	}
	refuse_cleanup() {
		local reason=$1 routine=$2
		shift
		grant_cleanup "$@"
		refuse_roles -v role_mqtt_publisher="$publisher"
		grep -Fq 'mqtt_publisher has forbidden access: an executable routine' "$output" || {
			log "missing routine privilege refusal for $reason"
			exit 1
		}
		q "$db" "DROP FUNCTION $routine" > /dev/null
	}
	refuse_cleanup 'wrong cleanup schema' "probes.$cleanup(integer)" void "$definer" "$catalog_owner" "$reader"
	refuse_cleanup 'cleanup overload' "public.$cleanup(bigint)" void "$definer" "$catalog_owner" "$reader"
	refuse_cleanup 'cleanup with a default argument' "$signature" void "$definer" "$catalog_owner" "$reader" "public.$cleanup(integer DEFAULT 1)"
	refuse_cleanup 'wrong cleanup return type' "$signature" integer "$definer" "$catalog_owner" "$reader"
	refuse_cleanup 'set-returning cleanup' "$signature" 'SETOF void' "$definer" "$catalog_owner" "$reader"
	refuse_cleanup 'wrong cleanup owner' "$signature" void "$definer" "$owner" "$reader"
	refuse_cleanup 'invoker cleanup' "$signature" void "SECURITY INVOKER $path" "$catalog_owner" "$reader"
	refuse_cleanup 'cleanup without fixed search path' "$signature" void 'SECURITY DEFINER' "$catalog_owner" "$reader"
	refuse_cleanup 'cleanup with public search path' "$signature" void 'SECURITY DEFINER SET search_path = public, pg_temp' "$catalog_owner" "$reader"
	refuse_cleanup 'cleanup with an additional setting' "$signature" void "$definer SET jit = off" "$catalog_owner" "$reader"
	refuse_cleanup 'public cleanup execution' "$signature" void "$definer" "$catalog_owner" PUBLIC
	refuse_cleanup 'grantable cleanup execution' "$signature" void "$definer" "$catalog_owner" "$reader WITH GRANT OPTION"
	q "$db" "CREATE PROCEDURE $signature LANGUAGE plpgsql $definer AS 'BEGIN NULL; END';
		REVOKE EXECUTE ON PROCEDURE $signature FROM PUBLIC;
		ALTER PROCEDURE $signature OWNER TO $catalog_owner" > /dev/null
	refuse_grant EXECUTE "PROCEDURE $signature" "$reader"
	q "$db" "DROP PROCEDURE $signature" > /dev/null
	grant_cleanup "$signature" void "$definer" "$catalog_owner" "$reader"
	run_roles -v role_mqtt_publisher="$publisher" || {
		grep -F 'mqtt_publisher has forbidden access:' "$output" >&2 || true
		log 'publisher provisioning refused the orphan cleanup grant from ADR-0071'
		exit 1
	}
	# Older installations still have PUBLIC EXECUTE on application routines until
	# migration 322. Do not expose them to the new login, even between commands.
	q "$db" 'CREATE TABLE public.migrations (migration integer);
		CREATE FUNCTION public.legacy_probe() RETURNS integer LANGUAGE SQL AS $$SELECT 1$$;
		GRANT EXECUTE ON FUNCTION public.legacy_probe() TO PUBLIC' > /dev/null
	run_roles -v role_mqtt_publisher="$publisher"
	[[ $(q "$db" "SELECT has_schema_privilege('$publisher', 'public', 'USAGE')") == f ]]
	q "$db" 'REVOKE EXECUTE ON FUNCTION public.legacy_probe() FROM PUBLIC' > /dev/null
	run_roles -v role_mqtt_publisher="$publisher"
	[[ $(q "$db" "SELECT has_schema_privilege('$publisher', 'public', 'USAGE')") == t ]]
	log 'publisher provisioning passed for prefixed and overridden names, optional and rotated credentials, and privilege refusals'
)
check_publisher_provisioning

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

# Exercise a password login after install, upgrade and restore. Reprovision after the managed
# objects exist so the privilege check sees the same objects as an operator rerunning it.
for db in "$FRESH" "$UPGRADED" "$RESTORED"; do
	MQTT_PUBLISHER_PASSWORD=rehearsal-publisher-release provision "$db"
	PGUSER=victual_mqtt_publisher PGPASSWORD=rehearsal-publisher-release q "$db" "
		SELECT * FROM public.mqtt_state_products LIMIT 1;
		SELECT * FROM public.mqtt_state_shopping_list LIMIT 1;
		SELECT * FROM public.mqtt_state_earliest LIMIT 1;
		SELECT * FROM public.mqtt_state_stock_dates LIMIT 1;
		SELECT * FROM public.mqtt_state_orphaned_flags LIMIT 1;
		SELECT * FROM public.mqtt_state_due_counts(CURRENT_DATE, CURRENT_DATE + 5);
		SELECT public.victual_local_to_instant(TIMESTAMP '2027-01-01', 'UTC', false);
		BEGIN;
		SET LOCAL victual.trace = 'on';
		SELECT public.mqtt_cleanup_orphaned_flag(-1);
		ROLLBACK" > /dev/null
	ledger_result=$(PGUSER=victual_mqtt_publisher PGPASSWORD=rehearsal-publisher-release \
		psql -X -qAt -v ON_ERROR_STOP=1 -d "$db" <<-'SQL'
		BEGIN;
		INSERT INTO public.mqtt_published_entities (object_id, payload_hash)
			VALUES ('publisher-rehearsal', 'before') RETURNING id IS NOT NULL;
		SELECT payload_hash FROM public.mqtt_published_entities WHERE object_id = 'publisher-rehearsal';
		UPDATE public.mqtt_published_entities SET payload_hash = 'after'
			WHERE object_id = 'publisher-rehearsal' RETURNING payload_hash;
		DELETE FROM public.mqtt_published_entities WHERE object_id = 'publisher-rehearsal' RETURNING object_id;
		SELECT count(*) FROM public.mqtt_published_entities WHERE object_id = 'publisher-rehearsal';
		ROLLBACK;
		SQL
	)
	if [[ $ledger_result != $'t\nbefore\nafter\npublisher-rehearsal\n0' ]]; then
		log "$db: publisher failed to insert, read, update and retract a ledger entry"
		exit 1
	fi
	if ! PGUSER=victual_mqtt_publisher PGPASSWORD=rehearsal-publisher-release q "$db" "
		SELECT session_user = 'victual_mqtt_publisher'
			AND has_schema_privilege('public', 'USAGE')
			AND NOT has_schema_privilege('public', 'CREATE')
			AND has_sequence_privilege('public.mqtt_published_entities_id_seq', 'USAGE')
			AND NOT has_sequence_privilege('public.mqtt_published_entities_id_seq', 'SELECT,UPDATE')
			AND NOT has_any_column_privilege('public.stock', 'SELECT')
			AND NOT has_any_column_privilege('public.products', 'SELECT')
			AND NOT has_table_privilege('public.mqtt_product_entities', 'DELETE')
			AND NOT has_schema_privilege('victual_auth', 'USAGE')" | grep -qx t; then
		log "$db: publisher privileges failed"
		exit 1
	fi
done

# The old owner still owns the installed function. Stop publisher access before
# provisioning a replacement, then verify a rebind restores the declared grant.
db=rehearsal1157_catalog
copy_of "$FRESH" "$db"
replace_catalog() {
	psql -X -q -v ON_ERROR_STOP=1 -v db="$db" -v role_catalog_owner=victual_next_catalog -d "$db" -f "$TARGET/deploy/postgres/roles.sql"
}
if replace_catalog > "$OUT/catalog-before.txt" 2>&1 || ! grep -Fq 'mqtt_publisher has forbidden access: an executable routine' "$OUT/catalog-before.txt"; then
	log 'expected a refusal while the prior catalog owner still grants access'
	exit 1
fi
PGUSER=victual_migrate PGPASSWORD=$MIGRATE_PASSWORD q "$db" 'SET ROLE victual_catalog_owner;
	REVOKE EXECUTE ON FUNCTION public.mqtt_cleanup_orphaned_flag(integer) FROM victual_mqtt_publisher' > /dev/null
replace_catalog > /dev/null
VICTUAL_DB_ROLE_CATALOG_OWNER=victual_next_catalog php_at "$TARGET" "$db" bin/victual-migrate --rebind-roles
replace_catalog > /dev/null
q "$db" 'INSERT INTO public.mqtt_product_entities (product_id) VALUES (-9351)' > /dev/null
PGUSER=victual_mqtt_publisher PGPASSWORD=rehearsal-publisher-release q "$db" 'SELECT public.mqtt_cleanup_orphaned_flag(-9351)' > /dev/null
if [[ $(q "$db" "SELECT NOT EXISTS (SELECT FROM public.mqtt_product_entities WHERE product_id = -9351)
	AND NOT has_table_privilege('victual_catalog_owner', 'public.mqtt_product_entities', 'DELETE')
	AND has_table_privilege('victual_next_catalog', 'public.mqtt_product_entities', 'DELETE')") != t ]]; then
	log 'catalog owner replacement left the wrong cleanup privileges'
	exit 1
fi
dropdb "$db"
log 'catalog owner replacement transferred flag cleanup'

log "schema rehearsal $([ $status -eq 0 ] && echo PASSED || echo FAILED)"
exit $status
