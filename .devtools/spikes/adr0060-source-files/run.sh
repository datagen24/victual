#!/usr/bin/env bash
#
# ADR-0060 acceptance prerequisite 2, end to end, on one PostgreSQL server. The superuser only
# provisions: it creates the database, runs deploy/postgres/roles.sql and owner-roles.sql, and
# makes the out-of-band changes the drift cases revert. Everything else runs as
# victual_migrate, and the privilege checks run as victual_app.
#
#   PGHOST=127.0.0.1 PGPORT=5432 SUPER_USER=postgres SUPER_PASSWORD=... \
#     .devtools/spikes/adr0060-source-files/run.sh
#
# Optional: SPIKE_DB (default adr0060_spike, dropped and recreated), MIGRATE_PASSWORD and
# APP_PASSWORD (random per run by default), SPIKE_ROLE_PREFIX (default spike_), PHP_PREPEND (an
# auto_prepend_file for PHP below 8.4: a PDO\Pgsql shim), SPIKE_COMMIT (recorded in the output).
#
# Exit status 0 when every case gives its expected result. Negative controls are cases whose
# expected result is a failure of the check they control.

set -uo pipefail

HERE=$(cd "$(dirname "$0")" && pwd)
TARGET=$(cd "$HERE/../../.." && pwd)
export PGHOST=${PGHOST:-127.0.0.1} PGPORT=${PGPORT:-5432}
export SUPER_USER=${SUPER_USER:?SUPER_USER} SUPER_PASSWORD=${SUPER_PASSWORD:?SUPER_PASSWORD}
export SPIKE_DB=${SPIKE_DB:-adr0060_spike} SPIKE_ROLE_PREFIX=${SPIKE_ROLE_PREFIX:-spike_}
# The two login roles' passwords are random per run unless given: the database is disposable.
export MIGRATE_PASSWORD=${MIGRATE_PASSWORD:-$(python3 -c 'import secrets; print(secrets.token_hex(16))')}
export APP_PASSWORD=${APP_PASSWORD:-$(python3 -c 'import secrets; print(secrets.token_hex(16))')}
P=$SPIKE_ROLE_PREFIX
FUNC=spike_stock_on_hand

case "$SPIKE_DB" in adr0060_*|victual_spike*) ;; *) echo "refusing: SPIKE_DB must start with adr0060_" >&2; exit 3 ;; esac

super() { PGPASSWORD=$SUPER_PASSWORD psql -U "$SUPER_USER" -d "$SPIKE_DB" -v ON_ERROR_STOP=1 -q "$@"; }
migrate_psql() { PGPASSWORD=$MIGRATE_PASSWORD psql -U victual_migrate -d "$SPIKE_DB" -v ON_ERROR_STOP=1 -q "$@"; }
php_run() { php ${PHP_PREPEND:+-d auto_prepend_file="$PHP_PREPEND"} "$@"; }

failures=0
results=()
section() { printf '\n=== %s\n' "$*"; }
# case <name> <expected exit: 0 or nonzero> <command...>
case_run() {
	local name=$1 expect=$2
	shift 2
	section "case: $name"
	"$@"
	local rc=$?
	local verdict
	if { [ "$expect" = 0 ] && [ $rc -eq 0 ]; } || { [ "$expect" = nonzero ] && [ $rc -ne 0 ]; }; then
		verdict=PASS
	else
		verdict=FAIL
		failures=$((failures + 1))
	fi
	echo "case: $name: exit $rc, expected $expect: $verdict"
	results+=("$verdict  $name")
}

section "provisioning"
echo "commit: ${SPIKE_COMMIT:-$(git -C "$TARGET" rev-parse HEAD)}"
PGPASSWORD=$SUPER_PASSWORD psql -U "$SUPER_USER" -d postgres -v ON_ERROR_STOP=1 -q \
	-c "DROP DATABASE IF EXISTS $SPIKE_DB" -c "CREATE DATABASE $SPIKE_DB" || exit 1
super -At -c 'SELECT version()'
for s in max_connections max_locks_per_transaction max_prepared_transactions; do
	printf '%s = %s\n' "$s" "$(super -At -c "SHOW $s")"
done
MIGRATE_PASSWORD=$MIGRATE_PASSWORD APP_PASSWORD=$APP_PASSWORD super -v db="$SPIKE_DB" -f "$TARGET/deploy/postgres/roles.sql" || exit 1
echo "roles.sql applied"

data=$(mktemp -d)
cat > "$data/config.php" <<-'PHPCONFIG'
	<?php
	Setting('DB_DRIVER', 'pgsql');
	Setting('DB_HOST', getenv('PGHOST'));
	Setting('DB_PORT', intval(getenv('PGPORT')));
	Setting('DB_NAME', getenv('SPIKE_DB'));
	Setting('DB_USER', 'victual_migrate');
	Setting('DB_PASSWORD', getenv('MIGRATE_PASSWORD'));
PHPCONFIG
start=$(date +%s.%N)
(cd "$TARGET" && VICTUAL_DATAPATH="$data" VICTUAL_BOOTSTRAP_ADMIN_PASSWORD=$(python3 -c 'import secrets; print(secrets.token_hex(16))') php_run bin/victual-migrate) 2>&1 | grep -v upload_max_filesize || exit 1
rm -rf "$data"
python3 -c "import sys; print(f'bin/victual-migrate as victual_migrate: {float(sys.argv[2]) - float(sys.argv[1]):.2f} s')" "$start" "$(date +%s.%N)"

# The global default revoke for victual_migrate goes in after the tree is migrated: the tree's
# 108 functions rely on PUBLIC EXECUTE today (ADR-0060 decision 6, last paragraph).
super -v prefix="$P" -f "$HERE/owner-roles.sql" || exit 1
migrate_psql -v prefix="$P" -f "$HERE/setup.sql" || exit 1
echo "owner-roles.sql and setup.sql applied"
super -c "SELECT rolname, rolcanlogin, rolinherit, rolsuper, rolcreaterole FROM pg_roles WHERE rolname LIKE '${P}%' OR rolname LIKE 'victual\\_%' ORDER BY 1"

section "privileges each operation needs"
php_run "$HERE/privileges.php" || failures=$((failures + 1))

check() { php_run "$HERE/pass.php" --check="$1" --label="$2"; }
# Runs a short command line that uses the functions above, in this shell.
sh_case() { eval "$1"; }
# pass_expect <fixture> <text the output must contain> [pass.php option]: prints the output.
pass_expect() {
	local out rc
	out=$(pass "$1" ${3:-})
	rc=$?
	printf '%s\n' "$out"
	[ $rc -eq 0 ] && grep -F -- "$2" <<< "$out" > /dev/null
}
pass() { php_run "$HERE/pass.php" --dir="$HERE/fixtures/$1" ${2:-}; }
pgtap() { PGPASSWORD=$SUPER_PASSWORD pg_prove -U "$SUPER_USER" -d "$SPIKE_DB" --set prefix="$P" ${1:-} "$HERE/tests/requirement6-privileges.sql"; }

case_run "create: the pass creates the SECURITY DEFINER function as its owner role" 0 \
	sh_case 'pass v1 --observe && check $FUNC after-create'
case_run "no-op: a second run with the same file applies nothing" 0 \
	sh_case 'pass_expect v1 "unchanged, nothing applied"'
case_run "replace: a body change replaces the function in place" 0 \
	sh_case 'pass v1b --observe && check $FUNC after-replace'
case_run "drop and recreate: a changed result type, and a file without REVOKE ... FROM PUBLIC" 0 \
	sh_case 'pass_expect v2 "dropped and recreated as" --observe && check $FUNC after-drop-and-recreate'
case_run "pgTAP draft for ADR-0059 3c requirement 6, after the drop and recreate" 0 pgtap -v

case_run "negative control: an owner without the global default revoke, and a file without REVOKE" nonzero \
	sh_case 'pass control && check spike_control_on_hand control'
migrate_psql -c 'DROP FUNCTION public.spike_control_on_hand(integer)' && echo "control function dropped by victual_migrate, the schema's owner"

section "drift: ACL changed out of band by the superuser"
super -c "GRANT EXECUTE ON FUNCTION public.$FUNC(integer) TO PUBLIC, ${P}intruder" && echo "granted EXECUTE to PUBLIC and ${P}intruder"
case_run "negative control: the committed-state check reports the ACL drift as unsafe" nonzero check $FUNC acl-drift
case_run "negative control: the pgTAP draft fails on the ACL drift" nonzero pgtap
case_run "ACL drift: detected, reverted and recorded" 0 \
	sh_case 'pass_expect v2 "drift recorded" && check $FUNC after-acl-revert'

section "drift: owner changed out of band to another owner role"
super -c "ALTER FUNCTION public.$FUNC(integer) OWNER TO ${P}household_owner" && echo "owner set to ${P}household_owner"
case_run "owner drift to another owner role: detected, reverted and recorded" 0 \
	sh_case 'pass_expect v2 "drift recorded" && check $FUNC after-owner-revert'

section "drift: owner changed out of band to the superuser"
super -c "ALTER FUNCTION public.$FUNC(integer) OWNER TO $SUPER_USER" && echo "owner set to $SUPER_USER"
case_run "owner drift to the superuser: detected, reverted and recorded" 0 \
	sh_case 'pass_expect v2 "drift recorded" && check $FUNC after-superuser-owner-revert'

section "drift: definition replaced out of band by the superuser"
super -c "CREATE OR REPLACE FUNCTION public.$FUNC(p_product_id INTEGER) RETURNS DOUBLE PRECISION LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp AS \$\$ SELECT 42::double precision \$\$" \
	&& echo "body replaced, search_path set to public, pg_temp"
case_run "definition drift: detected, reverted and recorded" 0 \
	sh_case 'pass_expect v2 "drift recorded" && check $FUNC after-definition-revert'

case_run "pgTAP draft for ADR-0059 3c requirement 6, after the drift reverts" 0 pgtap -v

# Decision 6 adds the global default revoke for victual_migrate as well as the owner roles. A
# view checks EXECUTE on the functions it calls as the role reading the view, so a function the
# migrating role creates (or drops and recreates) after that default is closed to victual_app.
consequence() {
	migrate_psql -c "CREATE FUNCTION public.spike_plain_double(x INTEGER) RETURNS INTEGER LANGUAGE sql IMMUTABLE AS \$\$ SELECT x * 2 \$\$" \
		-c "CREATE VIEW public.spike_plain_view AS SELECT public.spike_plain_double(21) AS d" || return 2
	super -At -c "SELECT 'PUBLIC EXECUTE on the new function: ' || has_function_privilege('public', 'public.spike_plain_double(integer)', 'EXECUTE')"
	local rc=0
	PGPASSWORD=$APP_PASSWORD psql -U victual_app -d "$SPIKE_DB" -v ON_ERROR_STOP=1 -At -c 'SELECT d FROM public.spike_plain_view' 2>&1 || rc=$?
	migrate_psql -c 'DROP VIEW public.spike_plain_view' -c 'DROP FUNCTION public.spike_plain_double(integer)'
	return $rc
}
case_run "consequence: with the global default revoke for victual_migrate, victual_app cannot read a view over a new plain function" nonzero consequence

section "schema_drift"
super -c "SELECT id, name, left(recorded_catalog_sha256, 16) AS recorded, left(found_catalog_sha256, 16) AS found, reverted FROM spike_schema_drift ORDER BY id"
super -c "SELECT kind, name, left(source_sha256, 16) AS source, left(catalog_sha256, 16) AS catalog, applied_at FROM spike_schema_objects"

case_run "lock counts and row types on the migrated tree" 0 php_run "$HERE/locks.php"

section "summary"
printf '%s\n' "${results[@]}"
echo "failures: $failures"
exit $((failures > 0))
