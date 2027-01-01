# Shared by the scripts in this directory. Sourced, not run.
#
# The server comes from PGHOST, PGPORT, PGUSER and PGPASSWORD; PGUSER is a superuser, which
# provisions and compares. The application code always connects as victual_migrate, the role a
# deployment's migrate step holds.

HERE=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
TARGET=$(cd "$HERE/../../.." && pwd)
ZONE=America/New_York
export PGHOST=${PGHOST:-127.0.0.1} PGPORT=${PGPORT:-5432} PGUSER=${PGUSER:?PGUSER, a superuser} PGPASSWORD=${PGPASSWORD-}

# roles.sql resets the passwords of victual_migrate and victual_app, which belong to the whole
# server and not to one database. On a server that anything else uses, that locks it out.
if [ "${REHEARSAL_DISPOSABLE_SERVER:-}" != 1 ]; then
	echo "refusing: this resets the passwords of the server's victual_migrate and victual_app roles." >&2
	echo "Set REHEARSAL_DISPOSABLE_SERVER=1 when nothing else uses the server at $PGHOST:$PGPORT." >&2
	exit 3
fi

export PGOPTIONS='-c client_min_messages=warning'
export MIGRATE_PASSWORD=rehearsal-migrate APP_PASSWORD=rehearsal-app

log() { printf '%s %s\n' "$(date -u +%H:%M:%S)" "$*" | tee -a "$OUT/rehearsal.log"; }
q() { psql -X -d "$1" -v ON_ERROR_STOP=1 -At -c "$2"; }
now() { date +%s.%N; }
since() { awk -v a="$1" -v b="$(now)" 'BEGIN { printf "%.2f", b - a }'; }

only_ours() {
	case "$1" in rehearsal1157_*) ;; *) echo "refusing to touch $1" >&2; exit 3 ;; esac
}

provision() {
	psql -X -q -v ON_ERROR_STOP=1 -v db="$1" -d "$1" -f "$TARGET/deploy/postgres/roles.sql" > /dev/null
}

fresh() {
	only_ours "$1"
	dropdb --if-exists "$1"
	createdb "$1"
	provision "$1"
}

copy_of() {
	only_ours "$2"
	dropdb --if-exists "$2"
	createdb -T "$1" "$2"
	# A template copy keeps the objects' privileges and not the database's own.
	provision "$2"
}

# Runs php in tree $1 against database $2, as victual_migrate; the rest is the command line.
php_at() {
	local tree=$1 db=$2
	shift 2
	mkdir -p "$OUT/data-$db"
	cat > "$OUT/data-$db/config.php" <<-'PHPCONFIG'
		<?php
		Setting('DB_DRIVER', 'pgsql');
		Setting('DB_HOST', getenv('PGHOST'));
		Setting('DB_PORT', intval(getenv('PGPORT')));
		Setting('DB_NAME', getenv('REHEARSAL_DB'));
		Setting('DB_USER', 'victual_migrate');
		Setting('DB_PASSWORD', getenv('MIGRATE_PASSWORD'));
	PHPCONFIG
	(cd "$tree" && REHEARSAL_DB=$db VICTUAL_DATAPATH="$OUT/data-$db" VICTUAL_BOOTSTRAP_ADMIN_PASSWORD="${REHEARSAL_ADMIN_PASSWORD:-rehearsal-admin-1157}" \
		php -d date.timezone=$ZONE -d display_errors=stderr -d memory_limit=1G "$@")
}

# ADR-0060 decision 8: pg_dump --schema-only without `--` comment lines and without the
# \restrict and \unrestrict lines, whose key pg_dump draws at random on every run.
schema_dump() {
	pg_dump --schema-only "$1" | grep -v -e '^--' -e '^\\restrict ' -e '^\\unrestrict ' > "$2"
}

snapshot() {
	php "$TARGET/.devtools/pgsql/upgrade-rehearsal/snapshot.php" "$PGHOST" "$1" > "$2"
}

record_environment() {
	log "server: $(q postgres 'SELECT version()')"
	log "settings: max_connections=$(q postgres 'SHOW max_connections') max_locks_per_transaction=$(q postgres 'SHOW max_locks_per_transaction') statement_timeout=$(q postgres 'SHOW statement_timeout')"
	log "source: $(git -C "$SOURCE" describe --tags --always) $(git -C "$SOURCE" rev-parse HEAD)"
	log "target: $(git -C "$TARGET" rev-parse HEAD)$(git -C "$TARGET" diff --quiet HEAD -- || echo ' (with uncommitted changes)')"
	log "php: $(php -r 'echo PHP_VERSION;')"
}
