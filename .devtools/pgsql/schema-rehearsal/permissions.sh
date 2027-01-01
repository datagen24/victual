#!/usr/bin/env bash
# Compare the actual 0.5.5 routes and saved grants to the candidate, using a
# template copy so that the source's write probes cannot change the upgrade.
set -euo pipefail
umask 077
SOURCE=$(cd "${1:?v0.5.5 checkout}" && pwd)
OUT=$(mkdir -p "${2:?scratch directory}" && cd "$2" && pwd)
. "$(dirname "$0")/lib.sh"

REHEARSAL_ADMIN_PASSWORD=$(php -r 'echo bin2hex(random_bytes(24));')
src=rehearsal1157_055
db=rehearsal1157_permissions
fresh "$src"
php_at "$SOURCE" "$src" bin/victual-migrate --quiet
check() {
	if [[ $2 != "$3" ]]; then
		echo "$1: expected $2, got $3" >&2
		exit 1
	fi
}
check "source migration" 319 "$(q "$src" 'SELECT max(migration) FROM migrations')"
psql -Xq -v ON_ERROR_STOP=1 -d "$src" -f "$HERE/permissions.sql"
check "keys after user deletion" 13 "$(q "$src" 'SELECT count(*) FROM api_keys')"
copy_of "$src" "$db"

# Compare the original 41 names by identity, direct source, role and effective access.
names=$(q "$src" "SELECT string_agg(quote_literal(name), ',') FROM permission_hierarchy")
check "original catalog" 41 "$(q "$src" 'SELECT count(*) FROM permission_hierarchy')"
saved() {
	q "$1" "SELECT 'user', id, username FROM users
		UNION ALL SELECT 'role', id, code FROM roles WHERE code <> 'HOUSEHOLD_MANAGER'
		UNION ALL SELECT 'membership', user_id, role_id::text FROM user_roles
		UNION ALL SELECT 'direct', user_id, name FROM user_permissions JOIN permission_hierarchy p ON p.id = permission_id WHERE name IN ($names)
		UNION ALL SELECT 'grant', role_id, name FROM role_permissions JOIN permission_hierarchy p ON p.id = permission_id
			WHERE name IN ($names) AND role_id NOT IN (SELECT id FROM roles WHERE code = 'HOUSEHOLD_MANAGER')
		UNION ALL SELECT DISTINCT 'effective', user_id, permission_name FROM user_permissions_resolved WHERE permission_name IN ($names)
		UNION ALL SELECT 'key', id, jsonb_build_array(api_key,user_id,key_type,expires,read_only)::text FROM api_keys ORDER BY 1,2,3"
}
saved "$src" > "$OUT/initial"
for pass in 1 2; do
	php_at "$TARGET" "$db" bin/victual-migrate
	saved "$db" > "$OUT/current"
	cmp "$OUT/initial" "$OUT/current"
	q "$db" 'SELECT id, api_key_id, service_account_id, package, version, maximum_package, revoked_at
		FROM victual_auth.service_credentials ORDER BY id' > "$OUT/pins-$pass"
	check "all existing keys remain unscoped" 13 "$(q "$db" 'SELECT count(*) FROM api_keys WHERE scoped = 0')"
	check "special key pins" 6 "$(q "$db" "SELECT count(*) FROM api_keys k
		JOIN victual_auth.api_key_types t ON t.key_type = k.key_type
		JOIN victual_auth.service_credentials c ON c.api_key_id = k.id AND c.package = t.package
		JOIN victual_auth.package_versions v ON v.package = c.package AND v.version = c.version
		JOIN victual_auth.package_versions old ON old.package = v.package AND old.version = 0
		WHERE c.version = 1 AND v.leaves = old.leaves AND c.maximum_package = t.package
		AND (c.revoked_at IS NOT NULL) = (k.description = 'old-feed')")"
	log "Pass $pass preserved the original grants, role assignments, effective access and all 13 keys. Six special keys have the expected package and revocation state."
done
cmp "$OUT/pins-1" "$OUT/pins-2"

port=${REHEARSAL_HTTP_PORT:-8398}
url=http://127.0.0.1:$port
probe() {
	local expected=$1 path=$2
	shift 2
	local code
	code=$(curl --silent --show-error --max-time 15 -o "$OUT/body" -w '%{http_code}' "$@" "$url$path")
	check "$path" "$expected" "$code"
}
key() {
	probe "$1" "/api/$3" -H "VICTUAL-API-KEY: test-$2" "${@:4}"
}
serve() (
	local tree=$1 database=$2 adult=$3 editor=$4 fields=$5 name pid
	cd "$tree"
	export VICTUAL_DATAPATH="$OUT/app-$database" VICTUAL_DB_DRIVER=pgsql VICTUAL_DB_HOST=$PGHOST VICTUAL_DB_PORT=$PGPORT
	export VICTUAL_DB_NAME=$database VICTUAL_DB_USER=victual_app VICTUAL_DB_PASSWORD=$APP_PASSWORD
	mkdir -p "$VICTUAL_DATAPATH/viewcache"
	php -d date.timezone="$ZONE" -S "127.0.0.1:$port" -t public public/index.php > "$OUT/$database.log" 2>&1 &
	pid=$!
	trap 'kill "$pid" 2>/dev/null || true; wait "$pid" || true' EXIT
	for _ in {1..100}; do
		curl -s --max-time 2 -o /dev/null "$url/login" && break
		sleep 0.1
	done
	kill -0 "$pid"
	printf '%s' "$REHEARSAL_ADMIN_PASSWORD" | probe 302 /login -c "$OUT/session" -d username=admin --data-urlencode password@-
	probe 200 /api/system/info -b "$OUT/session"
	environment() {
		php -r 'echo count(array_intersect(["php_version","sqlite_version","os","database_engine"], array_keys(json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR))));' "$OUT/body"
	}
	check "administrator recovery" 4 "$(environment)"
	key 200 adult system/info
	check "adult environment fields" "$fields" "$(environment)"
	for name in full limited assistant; do key 200 "$name" objects/locations; done
	key 403 empty objects/locations
	key 401 old-key objects/locations
	key 403 limited objects/locations -H 'Content-Type: application/json' -d '{"name":"Denied"}'
	key 200 full objects/locations -H 'Content-Type: application/json' -d '{"name":"Allowed"}'
	probe 200 '/api/calendar/ical?secret=test-calendar'
	key "$adult" adult "objects/tasks/$(q "$database" "SELECT id FROM tasks WHERE name = 'Adult deletion'")" -X DELETE
	key "$editor" editor "objects/tasks/$(q "$database" "SELECT id FROM tasks WHERE name = 'Editor deletion'")" -X DELETE
	if [[ $database == "$db" ]]; then
		probe 401 '/api/calendar/ical?secret=test-old-feed'
		q "$db" "DELETE FROM user_permissions WHERE user_id = (SELECT id FROM users WHERE username = 'direct')
			AND permission_id = (SELECT id FROM permission_hierarchy WHERE name = 'STOCK_VIEW')" > /dev/null
		for name in full limited assistant; do key 403 "$name" objects/locations; done
	fi
	log "$database passed local login, environment visibility, API key, calendar and task deletion probes."
)
serve "$SOURCE" "$src" 403 204 4
serve "$TARGET" "$db" 204 403 0
