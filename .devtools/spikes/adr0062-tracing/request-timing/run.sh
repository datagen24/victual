#!/usr/bin/env bash
# ADR-0062 request timing: whole HTTP requests with and without decision 2's prologue.
# Applies prologue.patch to the checkout for the duration of the run and reverts it on
# exit: the patch is never committed. Boots two demo instances from the same tree, one
# with VICTUAL_SPIKE_PROLOGUE=1, both against one database, then runs bench.py: first in
# production mode with an API key on every request, then in demo mode (no authentication).
#
# Needs PHP 8.4 with pdo_pgsql and opcache, composer dependencies installed, and
# PGHOST/PGPORT/PGUSER/PGPASSWORD for a role that may create a database.
#   ROUNDS=7 REQUESTS=100 .devtools/spikes/adr0062-tracing/request-timing/run.sh
set -euo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
ROOT=$(cd "$HERE/../../../.." && pwd)
OUT="${OUT:-$HERE/out}"
DB=victual_reqtiming
mkdir -p "$OUT"
cd "$ROOT"
git apply "$HERE/prologue.patch"
cleanup() {
	kill "${PIDS[@]}" 2>/dev/null || true
	git -C "$ROOT" apply -R "$HERE/prologue.patch" || true
}
PIDS=()
trap cleanup EXIT

echo "date: $(date -u +%FT%TZ)"
echo "commit: ${SPIKE_COMMIT:-$(git rev-parse HEAD)} (with prologue.patch applied for the run)"
echo "php: $(php -r 'echo PHP_VERSION;'), opcache: $(php -d opcache.enable_cli=1 -r 'echo function_exists("opcache_get_status") ? "loaded" : "absent";')"
echo "host: $(uname -srm), $(nproc) CPUs, $(grep -m1 'model name' /proc/cpuinfo | cut -d: -f2- | sed 's/^ //')"
echo "server: $(psql -XtAc 'SELECT version()' postgres)"

dropdb --if-exists "$DB"; createdb "$DB"
VDATA=$(mktemp -d)
cat > "$VDATA/config.php" <<PHPCONFIG
<?php
Setting('DB_DRIVER', 'pgsql');
Setting('DB_HOST', '$PGHOST');
Setting('DB_PORT', $PGPORT);
Setting('DB_NAME', '$DB');
Setting('DB_USER', '$PGUSER');
Setting('DB_PASSWORD', '$PGPASSWORD');
PHPCONFIG
# Every PHP process of this checkout needs the prepend while the patch is applied.
PHPOPTS=(-d opcache.enable_cli=1 -d opcache.validate_timestamps=0 -d auto_prepend_file="$HERE/prepend.php")
VICTUAL_MODE=demo VICTUAL_DATAPATH="$VDATA" php -d auto_prepend_file="$HERE/prepend.php" bin/victual-migrate --quiet
# start_instances MODE: one instance without the prologue on 8095, one with it on 8096.
start_instances() {
	local mode=$1
	VICTUAL_MODE=$mode VICTUAL_DATAPATH="$VDATA" VICTUAL_SPIKE_PROLOGUE=0 VICTUAL_SPIKE_TXLOG="$OUT/tx-off.log" \
		php "${PHPOPTS[@]}" -S 127.0.0.1:8095 -t public > "$OUT/php-$mode-off.log" 2>&1 &
	PIDS+=($!)
	VICTUAL_MODE=$mode VICTUAL_DATAPATH="$VDATA" VICTUAL_SPIKE_PROLOGUE=1 VICTUAL_SPIKE_TXLOG="$OUT/tx-on.log" \
		php "${PHPOPTS[@]}" -S 127.0.0.1:8096 -t public > "$OUT/php-$mode-on.log" 2>&1 &
	PIDS+=($!)
	sleep 2
}
stop_instances() { kill "${PIDS[@]}" 2>/dev/null || true; wait "${PIDS[@]}" 2>/dev/null || true; PIDS=(); }
tx_summary() {
	echo "transactions per request, and prologues sent, as the instances counted them:"
	python3 - "$OUT/tx-off.log" "$OUT/tx-on.log" <<'PY'
import collections, re, sys
for label, path in (("off", sys.argv[1]), ("on", sys.argv[2])):
    seen = collections.defaultdict(collections.Counter)
    for line in open(path):
        m, p, tx, sent = line.split()
        p = re.sub(r"/\d+(?=/|$)", "/{id}", p)
        seen[f"{m} {p}"][(int(tx), int(sent))] += 1
    for k in sorted(seen):
        counts = ", ".join(f"{tx} tx / {sent} prologues x{n}" for (tx, sent), n in sorted(seen[k].items()))
        print(f"  {label}: {k}: {counts}")
PY
}

echo
echo "=== generate the demo data, and check both instances render the overview"
start_instances demo
# The first GET / generates the demo data; wait until the overview renders on both.
curl -s -o /dev/null --max-time 600 http://127.0.0.1:8095/ || true
for port in 8095 8096; do
	for i in $(seq 1 120); do
		code=$(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:$port/stockoverview" || true)
		[ "$code" = 200 ] && break; sleep 2
	done
	echo "instance $port: /stockoverview -> $code"
	[ "$code" = 200 ] || { cat "$OUT"/php-demo-*.log; exit 1; }
done
stop_instances
echo
echo "=== 1. production mode: every request authenticates with an API key"
# A regular key for a user holding ADMIN, stored the way
# ApiKeyService::CreateApiKey() stores one: the SHA-256 of the key and its last four
# characters. The demo data stays, so the same products are booked.
KEY=$(od -An -N24 -tx1 /dev/urandom | tr -d ' \n')
HASH=$(printf %s "$KEY" | sha256sum | cut -d' ' -f1)
psql -X -q -v ON_ERROR_STOP=1 -d "$DB" -v h="$HASH" -v hint="${KEY: -4}" <<'SQL'
SELECT 'users: ' || string_agg(id || '=' || username, ', ' ORDER BY id) FROM users;
-- The lowest-id user holding ADMIN directly: demo data generation replaces the users the
-- first migration created, so the name 'admin' is not reliable here.
INSERT INTO api_keys (api_key, key_hint, user_id, expires, key_type, description)
SELECT :'h', :'hint', up.user_id, LOCALTIMESTAMP + interval '30 days', 'default', 'adr0062 request timing'
FROM user_permissions up JOIN permission_hierarchy ph ON ph.id = up.permission_id
WHERE ph.name = 'ADMIN' ORDER BY up.user_id LIMIT 1;
-- That user is the first administrator, flagged must_change_password by the migration that
-- printed its generated password; BaseAuthMiddleware refuses a flagged account's API keys
-- with 403. Clearing the flag stands in for the operator's first password change.
UPDATE users SET must_change_password = 0
WHERE id = (SELECT user_id FROM api_keys WHERE description = 'adr0062 request timing');
DO $$ BEGIN
    IF NOT EXISTS (SELECT 1 FROM api_keys WHERE description = 'adr0062 request timing') THEN
        RAISE EXCEPTION 'no user holds ADMIN; no API key was created';
    END IF;
END $$;
SELECT 'api key for ' || u.username || ', permissions: ' || string_agg(DISTINCT ph.name, ',')
FROM api_keys k JOIN users u ON u.id = k.user_id
JOIN user_permissions up ON up.user_id = u.id JOIN permission_hierarchy ph ON ph.id = up.permission_id
WHERE k.description = 'adr0062 request timing' GROUP BY u.username;
SQL
start_instances production
for port in 8095 8096; do
	without=$(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:$port/api/stock")
	with=$(curl -s -o /dev/null -w '%{http_code}' -H "VICTUAL-API-KEY: $KEY" "http://127.0.0.1:$port/api/stock")
	echo "instance $port: GET /api/stock without a key -> $without, with the key -> $with"
	[ "$without" = 401 ] && [ "$with" = 200 ] || { cat "$OUT"/php-production-*.log; exit 1; }
done
: > "$OUT/tx-off.log"; : > "$OUT/tx-on.log"
python3 "$HERE/bench.py" http://127.0.0.1:8095 http://127.0.0.1:8096 --rounds "${ROUNDS:-7}" --requests "${REQUESTS:-100}" \
	--no-page --header "VICTUAL-API-KEY: $KEY"
tx_summary
stop_instances
echo
echo "=== 2. demo mode: no authentication"
start_instances demo
: > "$OUT/tx-off.log"; : > "$OUT/tx-on.log"
python3 "$HERE/bench.py" http://127.0.0.1:8095 http://127.0.0.1:8096 --rounds "${ROUNDS:-7}" --requests "${REQUESTS:-100}"
tx_summary
stop_instances

echo "=== request timing done"
