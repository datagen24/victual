#!/usr/bin/env bash
# ADR-0062 acceptance prerequisites 1 to 3 (issue 1158), against one running PostgreSQL
# server. Setup runs as a superuser; every case runs as victual_app, a role created by
# deploy/postgres/roles.sql. See README.md.
#
#   LOG_CMD='docker logs pg 2>&1' SUPER_PASSWORD=… .devtools/spikes/adr0062-tracing/run.sh
#
# Environment:
#   LOG_CMD          required: a shell command that prints the server log so far
#   PGHOST, PGPORT   the server (default 127.0.0.1:5432), reached over TCP
#   SUPER_USER       a superuser for setup (default postgres); SUPER_PASSWORD its password
#   BENCH_RUNS       pgbench rounds per scenario (default 7); BENCH_SECONDS per run (10)
#   SKIP_BENCH=1     skip prerequisite 3
#   KEEP=1           leave the spike database and the server configuration in place
#
# Order: prerequisite 1 and 3 on the server as found, then prerequisite 2 after a superuser
# adds auto_explain to session_preload_libraries and %a to log_line_prefix (ALTER SYSTEM and
# a reload, no restart). A failed case stops the script with a non-zero exit.
set -euo pipefail
cd "$(dirname "$0")"
: "${LOG_CMD:?set LOG_CMD to a command that prints the server log}"
export PGHOST="${PGHOST:-127.0.0.1}" PGPORT="${PGPORT:-5432}"
SUPER_USER="${SUPER_USER:-postgres}"
BENCH_RUNS="${BENCH_RUNS:-7}"
BENCH_SECONDS="${BENCH_SECONDS:-10}"
DB=adr0062_spike
OUT="${OUT:-out}"
mkdir -p "$OUT"
NONCE=$(od -An -N4 -tx1 /dev/urandom | tr -d ' \n')
export MIGRATE_PASSWORD="spike-migrate-$NONCE" APP_PASSWORD="spike-app-$NONCE"
PARAMS=(auto_explain.log_min_duration auto_explain.log_nested_statements auto_explain.log_format
	auto_explain.log_parameter_max_length)

su_psql() { PGPASSWORD="${SUPER_PASSWORD:-}" psql -X -q -v ON_ERROR_STOP=1 -U "$SUPER_USER" "$@"; }
# Notices are the spike's "ok" lines; strip psql's location prefix from them.
app_psql() {
	PGAPPNAME=spike-app PGPASSWORD="$APP_PASSWORD" psql -X -q -tA -v ON_ERROR_STOP=1 -U victual_app -d "$DB" "$@" 2>&1 |
		sed -E 's/^psql:[^:]*:[0-9]+: (NOTICE|ERROR):  /\1: /; s/^NOTICE: /    /' | { grep -v '^$' || true; }
}
log_mark() { bash -c "$LOG_CMD" | wc -l; }
log_since() { sleep 1; bash -c "$LOG_CMD" | tail -n "+$(($1 + 1))"; }
rid() { echo "$1$(od -An -N12 -tx1 /dev/urandom | tr -d ' \n')"; }
check() { local claim=$1; shift; if "$@"; then echo "ok - $claim"; else echo "not ok - $claim"; exit 1; fi; }
header() { echo; echo "=== $*"; }

reset_server() {
	su_psql -d postgres -c 'ALTER SYSTEM RESET session_preload_libraries' -c 'ALTER SYSTEM RESET log_line_prefix' \
		-c 'SELECT pg_reload_conf()' >/dev/null
	for p in "${PARAMS[@]}"; do su_psql -d postgres -c "REVOKE SET ON PARAMETER $p FROM victual_app" >/dev/null 2>&1 || true; done
}
cleanup() {
	[ -n "${KEEP:-}" ] && return
	reset_server || true
	su_psql -d postgres -c "DROP DATABASE IF EXISTS $DB" >/dev/null 2>&1 || true
}
trap cleanup EXIT

header "environment"
echo "date: $(date -u +%FT%TZ)"
echo "commit: ${SPIKE_COMMIT:-$(git rev-parse HEAD 2>/dev/null || echo unknown)}"
echo "client: $(psql --version), $(pgbench --version)"
echo "host: $(uname -srm), $(nproc) CPUs, $(grep -m1 'model name' /proc/cpuinfo | cut -d: -f2- | sed 's/^ //')"
reset_server
su_psql -d postgres -c "DROP DATABASE IF EXISTS $DB" -c "CREATE DATABASE $DB" >/dev/null
su_psql -d "$DB" -v db="$DB" -f ../../../deploy/postgres/roles.sql >/dev/null
PGPASSWORD="$MIGRATE_PASSWORD" psql -X -q -v ON_ERROR_STOP=1 -U victual_migrate -d "$DB" -f schema.sql
VERSION_NUM=$(su_psql -d "$DB" -tAc 'SHOW server_version_num')
MAJOR=$((VERSION_NUM / 10000))
if [ "$MAJOR" -ge 16 ]; then REQUIRED=("${PARAMS[@]}"); else REQUIRED=("${PARAMS[@]:0:3}"); fi
su_psql -d "$DB" -tA <<'EOF'
SELECT 'server: ' || version();
SELECT 'settings: shared_preload_libraries=''' || current_setting('shared_preload_libraries')
    || ''' session_preload_libraries=''' || current_setting('session_preload_libraries')
    || ''' log_min_messages=' || current_setting('log_min_messages')
    || ' log_line_prefix=''' || current_setting('log_line_prefix') || '''';
SELECT 'roles: ' || string_agg(rolname || CASE WHEN rolsuper THEN ' (superuser)' ELSE ' (not superuser)' END, ', ' ORDER BY rolname)
FROM pg_roles WHERE rolname IN ('victual_app', 'victual_migrate');
EOF
echo "required plan-capture parameters on PostgreSQL $MAJOR: ${REQUIRED[*]}"

# ---------------------------------------------------------------------------------------
header "prerequisite 1: the server as found, the application as victual_app"

echo "--- 1.1 role and server: no superuser, auto_explain not loaded"
app_psql <<'EOF'
SELECT spike_assert(current_user = 'victual_app' AND NOT rolsuper, 'connected as victual_app, which is not a superuser')
FROM pg_roles WHERE rolname = current_user;
SELECT spike_assert(NOT EXISTS (SELECT 1 FROM pg_settings WHERE name LIKE 'auto_explain.%'),
    'no auto_explain parameter in pg_settings: the library is not loaded');
SELECT spike_assert(current_setting('log_min_messages') IN ('warning', 'error', 'log', 'notice', 'info', 'debug1', 'debug2', 'debug3', 'debug4', 'debug5'),
    'victual_app reads log_min_messages for decision 7''s log check: ' || current_setting('log_min_messages'));
EOF

echo "--- 1.2 untraced prologue: values set, helper is a no-op"
R=$(rid p1u-); M=$(log_mark)
app_psql -v rid="$R" -v app="victual/$R" <<'EOF'
\set prologue `cat prologue-untraced.sql`
BEGIN;
:prologue \bind :rid :app \gset p_
SELECT spike_assert(current_setting('victual.request_id') = :'rid', 'victual.request_id is the identifier');
SELECT spike_assert(current_setting('application_name') = :'app', 'application_name is victual/<identifier>');
SELECT spike_assert(NOT victual_tracing(), 'victual_tracing() is false without victual.trace');
SELECT spike_assert(victual_trace('probe', 'note', '{}') = false, 'victual_trace() returns false and logs nothing');
INSERT INTO spike_bookings (product_id, amount) VALUES (1, 10);
COMMIT;
EOF
log_since "$M" > "$OUT/p1.2.log"
check "no log line names the untraced identifier" python3 logscan.py absent "$R" < "$OUT/p1.2.log"

echo "--- 1.3 traced prologue with plan capture requested: detection reports auto_explain absent"
R=$(rid p1t-); M=$(log_mark)
app_psql -v rid="$R" -v app="victual/$R" <<'EOF'
\set prologue `cat prologue-traced.sql`
BEGIN;
:prologue \bind :rid :app true \gset p_
\echo prologue returned: request_id=:p_request_id application_name=:p_application_name trace=:p_trace plan_capture=:p_plan_capture
SELECT spike_assert(:'p_plan_capture' = 'f', 'plan_capture is false, and the statement raised no error');
SELECT spike_assert(victual_tracing(), 'victual_tracing() is true');
INSERT INTO spike_bookings (product_id, amount) VALUES (1, 2);
COMMIT;
EOF
log_since "$M" > "$OUT/p1.3.log"
check "the traced booking wrote victual_trace lines with the identifier, booking trigger before stock trigger" \
	python3 logscan.py trace "$R" --order spike_bookings_apply,spike_stock_written < "$OUT/p1.3.log"
check "the slice has no plan" python3 logscan.py noplans < "$OUT/p1.3.log"
echo "    the other entries each trace line brought with it (log_error_verbosity and log_min_error_statement as found):"
grep -E ' (CONTEXT|STATEMENT): ' "$OUT/p1.3.log" | sed -E 's/^.* (CONTEXT|STATEMENT): /\1: /' | sed 's/^/      /'

echo "--- 1.4 scope: savepoint rollback, commit, rollback, and a prologue outside a transaction"
R=$(rid p1s-)
app_psql -v rid="$R" -v app="victual/$R" <<'EOF'
\set prologue `cat prologue-traced.sql`
\set ON_ERROR_STOP off
BEGIN;
:prologue \bind :rid :app false \gset p_
SAVEPOINT a;
SELECT set_config('victual.request_id', 'inner', true), set_config('victual.trace', 'off', true),
       set_config('application_name', 'inner', true) \g /dev/null
ROLLBACK TO SAVEPOINT a;
SELECT spike_assert(current_setting('victual.request_id') = :'rid' AND victual_tracing()
    AND current_setting('application_name') = :'app',
    'ROLLBACK TO a savepoint reverts values set inside it and keeps the prologue''s');
SAVEPOINT b;
\echo '    (the next statement fails on purpose)'
INSERT INTO spike_bookings (product_id, amount) VALUES (1, -100000);
ROLLBACK TO SAVEPOINT b;
SELECT spike_assert(current_setting('victual.request_id') = :'rid' AND victual_tracing(),
    'a failed statement rolled back to a savepoint leaves the prologue''s values');
COMMIT;
\set ON_ERROR_STOP on
SELECT spike_assert(coalesce(current_setting('victual.request_id', true), '') = '' AND NOT victual_tracing()
    AND current_setting('application_name') = 'spike-app',
    'after COMMIT: request_id empty, tracing off, application_name back to the connection''s');
BEGIN;
:prologue \bind :rid :app false \g /dev/null
ROLLBACK;
SELECT spike_assert(coalesce(current_setting('victual.request_id', true), '') = '' AND NOT victual_tracing()
    AND current_setting('application_name') = 'spike-app', 'after ROLLBACK: the same');
:prologue \bind :rid :app false \g /dev/null
SELECT spike_assert(coalesce(current_setting('victual.request_id', true), '') = '' AND NOT victual_tracing(),
    'a prologue sent outside BEGIN does not reach the next statement');
EOF

# ---------------------------------------------------------------------------------------
if [ -z "${SKIP_BENCH:-}" ]; then
	header "prerequisite 3: off-cost, tracing off, the server as found"
	BR=$(rid "")
	echo "method: pgbench -n -M prepared -c 1 -j 1 -T $BENCH_SECONDS as victual_app over TCP, $BENCH_RUNS interleaved rounds"
	CSV="$OUT/bench-pg$MAJOR.csv"
	echo "round,scenario,latency_ms,tps" > "$CSV"
	for round in $(seq 1 "$BENCH_RUNS"); do
		su_psql -d "$DB" -c 'TRUNCATE bench_plain, bench_traced' -c 'VACUUM ANALYZE bench_plain, bench_traced' >/dev/null
		for s in tx-plain tx-roundtrip tx-prologue tx-tracepoint rows-plain rows-tracepoint; do
			out=$(PGPASSWORD="$APP_PASSWORD" pgbench -n -M prepared -c 1 -j 1 -T "$BENCH_SECONDS" -U victual_app \
				-D rid="$BR" -D app="victual/$BR" -f "bench-$s.sql" "$DB" 2>&1)
			lat=$(sed -nE 's/^latency average = ([0-9.]+) ms$/\1/p' <<<"$out")
			tps=$(sed -nE 's/^tps = ([0-9.]+) \(without initial connection time\)$/\1/p' <<<"$out")
			[ -n "$lat" ] || { echo "pgbench failed for $s:"; echo "$out"; exit 1; }
			echo "$round,$s,$lat,$tps" >> "$CSV"
		done
		echo "round $round done"
	done
	python3 summarise.py "$CSV"
fi

# ---------------------------------------------------------------------------------------
header "prerequisite 2: auto_explain in session_preload_libraries"
su_psql -d postgres -tA <<'EOF'
ALTER SYSTEM SET session_preload_libraries = 'auto_explain';
ALTER SYSTEM SET log_line_prefix = '%m [%p] app=%a ';
SELECT 'reloaded: ' || pg_reload_conf();
EOF
sleep 1
grant() { for p in "$@"; do su_psql -d postgres -c "GRANT SET ON PARAMETER $p TO victual_app" >/dev/null; done; }
revoke() { for p in "$@"; do su_psql -d postgres -c "REVOKE SET ON PARAMETER $p FROM victual_app" >/dev/null; done; }
show_grants() {
	app_psql -tA <<'EOF'
SELECT 'victual_app may SET: ' || string_agg(name || '=' || has_parameter_privilege(current_user, name, 'SET'), ' ' ORDER BY name)
FROM pg_settings WHERE name IN ('auto_explain.log_min_duration', 'auto_explain.log_nested_statements',
    'auto_explain.log_format', 'auto_explain.log_parameter_max_length');
EOF
}
# One traced transaction: the prologue with plan capture requested or not, then a booking
# whose trigger reads spike_stock_totals and writes spike_stock.
traced_booking() {
	app_psql -v rid="$1" -v app="victual/$1" -v want="$2" -v expect="$3" <<'EOF'
\set prologue `cat prologue-traced.sql`
BEGIN;
:prologue \bind :rid :app :want \gset p_
\echo prologue returned: trace=:p_trace plan_capture=:p_plan_capture
SELECT spike_assert(:'p_plan_capture' = :'expect', 'plan_capture is ' || :'expect');
INSERT INTO spike_bookings (product_id, amount) VALUES (1, 1);
COMMIT;
EOF
}

echo "--- 2.0 the library is loaded for victual_app's sessions"
app_psql <<'EOF'
SELECT spike_assert(EXISTS (SELECT 1 FROM pg_settings WHERE name = 'auto_explain.log_min_duration'),
    'auto_explain parameters are in pg_settings: ' || (SELECT string_agg(name, ' ' ORDER BY name)
        FROM pg_settings WHERE name LIKE 'auto_explain.%'));
EOF

echo "--- 2.1 every required grant: a traced, plan-captured booking logs the nested plan of the view"
grant "${REQUIRED[@]}"; show_grants
R=$(rid p2a-); M=$(log_mark)
traced_booking "$R" true t
log_since "$M" > "$OUT/p2.1.log"
check "nested plans tagged app=victual/<identifier>, one reading spike_stock_totals inside the trigger" \
	python3 logscan.py plans "victual/$R" --view spike_stock_totals < "$OUT/p2.1.log"
check "victual_trace lines carry the same identifier" python3 logscan.py trace "$R" < "$OUT/p2.1.log"

missing_cases=("${REQUIRED[@]:0:3}")
[ "$MAJOR" -ge 16 ] && missing_cases+=("${REQUIRED[3]}")
n=0
for p in "${missing_cases[@]}"; do
	n=$((n + 1))
	echo "--- 2.2.$n grant on $p missing: the transaction succeeds without plans"
	revoke "$p"; show_grants
	R=$(rid "p2m$n-"); M=$(log_mark)
	traced_booking "$R" true f
	log_since "$M" > "$OUT/p2.2.$n.log"
	check "no plan in the slice" python3 logscan.py noplans < "$OUT/p2.2.$n.log"
	check "victual_trace lines still carry the identifier" python3 logscan.py trace "$R" < "$OUT/p2.2.$n.log"
	out=$(app_psql -v ON_ERROR_STOP=0 -c "BEGIN" -c "SELECT set_config('$p', '0', true)" -c "ROLLBACK" || true)
	check "control: an unguarded set_config of $p is refused ($(grep -o 'permission denied to set parameter "[^"]*"' <<<"$out" | head -1))" \
		grep -q 'permission denied to set parameter' <<<"$out"
	grant "$p"
done

echo "--- 2.3 tracing on, plan capture not requested (DB_TRACE=all, no header): no plans"
R=$(rid p2n-); M=$(log_mark)
traced_booking "$R" false f
log_since "$M" > "$OUT/p2.3.log"
check "no plan in the slice" python3 logscan.py noplans < "$OUT/p2.3.log"
check "victual_trace lines carry the identifier" python3 logscan.py trace "$R" < "$OUT/p2.3.log"

echo "--- 2.4 credential wrapper: a session-key lookup inside it leaves no key in the log; outside it does"
K_IN=$(rid key-inside-); K_OUT=$(rid key-outside-)
su_psql -d "$DB" -c "INSERT INTO spike_sessions VALUES ('$K_IN', 7), ('$K_OUT', 8)" >/dev/null
R=$(rid p2k-); M=$(log_mark)
app_psql -v rid="$R" -v app="victual/$R" -v kin="$K_IN" -v kout="$K_OUT" <<'EOF'
\set prologue `cat prologue-traced.sql`
BEGIN;
:prologue \bind :rid :app true \gset p_
SELECT spike_assert(:'p_plan_capture' = 't', 'plan capture active');
-- The wrapper: remember the threshold, switch capture off, look up, restore.
SELECT current_setting('auto_explain.log_min_duration') AS prev \gset
SELECT set_config('auto_explain.log_min_duration', '-1', true) \g /dev/null
SELECT user_id FROM spike_sessions WHERE session_key = $1 \bind :kin \g /dev/null
SELECT set_config('auto_explain.log_min_duration', :'prev', true) \g /dev/null
-- The same lookup with no wrapper.
SELECT user_id FROM spike_sessions WHERE session_key = $1 \bind :kout \g /dev/null
COMMIT;
EOF
log_since "$M" > "$OUT/p2.4.log"
check "the key looked up inside the wrapper is not in the log" python3 logscan.py absent "$K_IN" < "$OUT/p2.4.log"
check "the key looked up outside the wrapper is in the log" python3 logscan.py present "$K_OUT" < "$OUT/p2.4.log"
echo "    where it appears:"; grep -n -- "$K_OUT" "$OUT/p2.4.log" | sed 's/^/      /'

header "all cases passed on PostgreSQL $MAJOR"
