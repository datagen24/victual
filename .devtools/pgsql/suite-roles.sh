# The database roles the test suites run as. Sourced, not run.
#
# A deployment gives its application one login and its migrations another, and neither is a
# superuser. The suites do the same: whatever the application does runs as `app`, whatever
# bin/victual-migrate does runs as `migrate`, and the superuser the caller names in PGUSER makes
# databases and roles and does nothing else.
#
#   suite_roles_use          takes PGUSER and PGPASSWORD as the superuser's, and points both at `app`
#   suite_roles_provision    makes the ten roles and an empty database every other one is copied from
#   build_migrated_template  makes the migrated database the tests' own ones are copied from
#   as_admin <command>       runs a command as the superuser
#   as_migrate <command>     runs a command as the migrating role
#   fresh_database <name>    drops and makes a database with nothing in it but the roles' grants
#   migrated_database <name> the same, migrated by bin/victual-migrate
#   principal_database <name> the same, with what the transaction principal's pgTAP files read
#   principal_files          the pgTAP files that have to run as the application, one a line
#
# SUITE_ROLE_PREFIX names the roles (default victual_). Two suites sharing a server at the same
# time need a prefix each.
#
# These names are exported, because the tests need all three logins as well:
#   SUITE_ADMIN_USER, SUITE_ADMIN_PASSWORD      SUITE_MIGRATE_USER, SUITE_MIGRATE_PASSWORD
#   PGUSER, PGPASSWORD                          the application's

VICTUAL_ROOT="${VICTUAL_ROOT:-$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)}"

suite_roles_use() {
	# Set already when one suite script starts another: PGUSER is the application's by then.
	export SUITE_ADMIN_USER="${SUITE_ADMIN_USER:-$PGUSER}"
	export SUITE_ADMIN_PASSWORD="${SUITE_ADMIN_PASSWORD:-$PGPASSWORD}"
	export SUITE_ROLE_PREFIX="${SUITE_ROLE_PREFIX:-victual_}"
	export VICTUAL_DB_ROLE_PREFIX="$SUITE_ROLE_PREFIX"

	export SUITE_PUBLISHER_USER="${SUITE_ROLE_PREFIX}mqtt_publisher"
	export SUITE_MIGRATE_USER="${SUITE_ROLE_PREFIX}migrate"
	# The roles exist on a throwaway server only. They share the password its superuser was given,
	# so that there is no second one to pass around.
	export SUITE_MIGRATE_PASSWORD="$SUITE_ADMIN_PASSWORD"
	export PGUSER="${SUITE_ROLE_PREFIX}app"
	export PGPASSWORD="$SUITE_ADMIN_PASSWORD"

	export SUITE_EMPTY_DB="${SUITE_ROLE_PREFIX}suite_empty"
	export SUITE_MIGRATED_DB="${SUITE_ROLE_PREFIX}suite_migrated"
}

as_admin() {
	PGUSER="$SUITE_ADMIN_USER" PGPASSWORD="$SUITE_ADMIN_PASSWORD" "$@"
}

as_migrate() {
	PGUSER="$SUITE_MIGRATE_USER" PGPASSWORD="$SUITE_MIGRATE_PASSWORD" "$@"
}

suite_roles_provision() {
	local attributes

	PGOPTIONS='-c client_min_messages=warning' as_admin dropdb --if-exists --force "$SUITE_EMPTY_DB" && as_admin createdb "$SUITE_EMPTY_DB" || return 1
	MIGRATE_PASSWORD="$SUITE_MIGRATE_PASSWORD" APP_PASSWORD="$PGPASSWORD" MQTT_PUBLISHER_PASSWORD="$SUITE_ADMIN_PASSWORD" PGOPTIONS='-c client_min_messages=warning' as_admin \
		psql -X -q -v ON_ERROR_STOP=1 -d "$SUITE_EMPTY_DB" -v db="$SUITE_EMPTY_DB" -v role_prefix="$SUITE_ROLE_PREFIX" \
		-f "$VICTUAL_ROOT/deploy/postgres/roles.sql" || return 1

	# For the transaction principal's pgTAP files: a login that exists and has been given nothing. Made
	# here because two phases use it, and they may run at the same time.
	as_admin psql -X -q -v ON_ERROR_STOP=1 -d "$SUITE_EMPTY_DB" -v second="${SUITE_ROLE_PREFIX}second_login" <<-'SQL' || return 1
		SELECT format('CREATE ROLE %I LOGIN', :'second') WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = :'second') \gexec
	SQL

	# What the rest of the run claims to show depends on this, so it is checked and printed rather
	# than assumed: neither login can do more than a deployment's can.
	attributes=$(as_admin psql -X -At -v ON_ERROR_STOP=1 -d "$SUITE_EMPTY_DB" -v app="$PGUSER" -v migrate="$SUITE_MIGRATE_USER" <<-'SQL'
		SELECT rolname FROM pg_roles
		WHERE rolname IN (:'app', :'migrate')
			AND (rolsuper OR rolcreaterole OR rolcreatedb OR rolbypassrls OR rolreplication OR NOT COALESCE(rolconfig, '{}') <@ ARRAY['jit=off']
				OR EXISTS (SELECT 1 FROM pg_auth_members m JOIN pg_roles g ON g.oid = m.roleid WHERE m.member = pg_roles.oid AND g.rolname LIKE 'pg\_%')
				OR EXISTS (SELECT 1 FROM pg_parameter_acl p, aclexplode(p.paracl) AS a WHERE a.grantee IN (pg_roles.oid, 0)))
	SQL
	) || return 1

	if [ -n "$attributes" ]; then
		printf 'these logins hold more than a deployment gives them: %s\n' "$attributes" >&2
		return 1
	fi

	printf 'the application runs as %s and migrations as %s; neither is a superuser, can create roles or databases, or holds a server setting other than jit=off\n' \
		"$PGUSER" "$SUITE_MIGRATE_USER"
}

# A copy has the objects' privileges and not the database's own, which is why roles.sql's three
# statements about the database are repeated here.
copy_database() {
	PGOPTIONS='-c client_min_messages=warning' as_admin dropdb --if-exists --force "$2" && as_admin createdb -T "$1" "$2" || return 1
	as_admin psql -X -q -v ON_ERROR_STOP=1 -d "$2" -v db="$2" -v publisher="$SUITE_PUBLISHER_USER" -v app="$PGUSER" -v migrate="$SUITE_MIGRATE_USER" <<-'SQL'
		REVOKE ALL ON DATABASE :"db" FROM PUBLIC;
		GRANT CONNECT ON DATABASE :"db" TO :"migrate", :"app", :"publisher";
		GRANT CREATE ON DATABASE :"db" TO :"migrate";
	SQL
}

fresh_database() {
	copy_database "$SUITE_EMPTY_DB" "$1" || { printf 'could not create %s\n' "$1" >&2; exit 1; }
}

# Migrated once per run, by the real command, and copied from then on.
build_migrated_template() {
	local datapath="$SUITE_SCRATCH/migrated-template-data"

	fresh_database "$SUITE_MIGRATED_DB"
	rm -rf "$datapath"
	mkdir -p "$datapath"
	VICTUAL_DATAPATH="$datapath" VICTUAL_DB_DRIVER=pgsql VICTUAL_DB_HOST="$PGHOST" VICTUAL_DB_PORT="$PGPORT" \
		VICTUAL_DB_NAME="$SUITE_MIGRATED_DB" VICTUAL_DB_USER="$SUITE_MIGRATE_USER" VICTUAL_DB_PASSWORD="$SUITE_MIGRATE_PASSWORD" \
		php "$VICTUAL_ROOT/bin/victual-migrate" --quiet || return 1
	rm -rf "$datapath"
	export SUITE_TEMPLATES_READY=1
}

migrated_database() {
	copy_database "$SUITE_MIGRATED_DB" "$1" || { printf 'could not create %s\n' "$1" >&2; exit 1; }
}

# pgTAP's own bookkeeping and the shadowing tests make temporary tables, which a deployment does not
# let the application do.
principal_database() {
	migrated_database "$1"
	as_admin psql -X -q -v ON_ERROR_STOP=1 -d "$1" -v db="$1" -v app="$PGUSER" <<-'SQL' \
		&& as_migrate psql -X -q -v ON_ERROR_STOP=1 -d "$1" -v role_prefix="$SUITE_ROLE_PREFIX" -f "$VICTUAL_ROOT/.devtools/pgtap/fixtures/principal.sql" \
		|| { printf 'could not prepare %s\n' "$1" >&2; exit 1; }
		CREATE EXTENSION IF NOT EXISTS pgtap;
		GRANT TEMPORARY ON DATABASE :"db" TO :"app";
	SQL
}

principal_files() {
	grep -l '^-- @runs-as: application$' "$VICTUAL_ROOT/.devtools/pgtap/"*.sql
}
