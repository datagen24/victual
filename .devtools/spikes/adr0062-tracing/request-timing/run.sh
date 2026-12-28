#!/usr/bin/env bash
# ADR-0062 request timing: whole HTTP requests with and without decision 2's prologue.
# Applies prologue.patch to the checkout for the duration of the run and reverts it on
# exit: the patch is never committed. Boots two demo instances from the same tree, one
# with VICTUAL_SPIKE_PROLOGUE=1, both against one database, then runs bench.py.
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
: > "$OUT/tx-off.log"; : > "$OUT/tx-on.log"
VICTUAL_MODE=demo VICTUAL_DATAPATH="$VDATA" VICTUAL_SPIKE_PROLOGUE=0 VICTUAL_SPIKE_TXLOG="$OUT/tx-off.log" \
	php "${PHPOPTS[@]}" -S 127.0.0.1:8095 -t public > "$OUT/php-off.log" 2>&1 &
PIDS+=($!)
VICTUAL_MODE=demo VICTUAL_DATAPATH="$VDATA" VICTUAL_SPIKE_PROLOGUE=1 VICTUAL_SPIKE_TXLOG="$OUT/tx-on.log" \
	php "${PHPOPTS[@]}" -S 127.0.0.1:8096 -t public > "$OUT/php-on.log" 2>&1 &
PIDS+=($!)
sleep 2
# The first GET / generates the demo data; wait until the overview renders on both.
curl -s -o /dev/null --max-time 600 http://127.0.0.1:8095/ || true
for port in 8095 8096; do
	for i in $(seq 1 120); do
		code=$(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:$port/stockoverview" || true)
		[ "$code" = 200 ] && break; sleep 2
	done
	echo "instance $port: /stockoverview -> $code"
	[ "$code" = 200 ] || { cat "$OUT/php-$([ $port = 8095 ] && echo off || echo on).log"; exit 1; }
done
: > "$OUT/tx-off.log"; : > "$OUT/tx-on.log"

python3 "$HERE/bench.py" http://127.0.0.1:8095 http://127.0.0.1:8096 --rounds "${ROUNDS:-7}" --requests "${REQUESTS:-100}"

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
echo "=== request timing done"
