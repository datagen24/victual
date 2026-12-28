#!/usr/bin/env bash
# Trusted actor context spike (ADR-0063, issue 1179). Starts postgres:<version> in Docker, and
# PgBouncer in transaction mode in front of it. Two databases per server, each provisioned with
# a different role prefix, the second also with per-role names. Everything after provisioning
# runs as the non-superuser roles, except the steps that make a role unsafe on purpose.
#
#   .devtools/spikes/trusted-actor-context/run.sh            # 15 and 16
#   VERSIONS=16 .devtools/spikes/trusted-actor-context/run.sh
#
# Environment:
#   VERSIONS         PostgreSQL major versions to run, in turn (default "15 16")
#   BENCH_RUNS       read-path pgbench rounds (default 7); BENCH_SECONDS per run (default 10)
#   SKIP_BENCH=1     skip both cost measurements
#   OUT              directory for the benchmark CSV files (default: a new temporary directory)
#   KEEP=1           leave the containers running
#
# Needs docker, and a psql and pgbench client of version 16 or later (psql's \bind). A failed
# case stops the script with a non-zero exit. Removes its containers on exit.
set -euo pipefail
cd "$(dirname "$0")"
VERSIONS="${VERSIONS:-15 16}"
BENCH_RUNS="${BENCH_RUNS:-7}"
BENCH_SECONDS="${BENCH_SECONDS:-10}"
OUT="${OUT:-$(mktemp -d)}"
mkdir -p "$OUT"
NET=tac-spike
PSQL=(psql -X -q -v ON_ERROR_STOP=1)
export PGPASSWORD=spike PGHOST=127.0.0.1
cleanup() { for v in $VERSIONS; do docker rm -f "tac-pg$v" "tac-bouncer$v" >/dev/null 2>&1 || true; done; docker network rm "$NET" >/dev/null 2>&1 || true; }
trap '[ -n "${KEEP:-}" ] || cleanup' EXIT
fail() { echo "not ok - $*"; exit 1; }

client=$(psql --version | grep -oE '[0-9]+' | head -1)
[ "$client" -ge 16 ] || { echo "psql 16 or later is needed for \\bind; found $(psql --version)"; exit 1; }
echo "=== environment"
echo "date: $(date -u +%FT%TZ)"
echo "commit: ${SPIKE_COMMIT:-$(git rev-parse HEAD 2>/dev/null || echo unknown)}${SPIKE_HEAD:+ (branch head $SPIKE_HEAD)}"
echo "client: $(psql --version), $(pgbench --version)"
echo "host: $(uname -srm), $(nproc) CPUs, $(grep -m1 'model name' /proc/cpuinfo | cut -d: -f2- | sed 's/^ //')"

cleanup
docker network create "$NET" >/dev/null

for v in $VERSIONS; do
	port=$((54300 + v)); bport=$((64300 + v))
	echo "=== PostgreSQL $v ==="
	docker pull -q "postgres:$v" >/dev/null
	echo "image: $(docker image inspect --format '{{index .RepoDigests 0}}' "postgres:$v")"
	docker run -d --name "tac-pg$v" --network "$NET" -e POSTGRES_PASSWORD=spike -p "$port:5432" "postgres:$v" >/dev/null
	until docker exec "tac-pg$v" pg_isready -U postgres -q 2>/dev/null && "${PSQL[@]}" -p "$port" -U postgres -c 'SELECT 1' >/dev/null 2>&1; do sleep 1; done
	"${PSQL[@]}" -p "$port" -U postgres -tAc 'SELECT version()'

	# spike_a: the default prefix and no per-role names. spike_b: another prefix, and two owner
	# roles named one by one (ADR-0063 decision 7, answered question 4).
	for spec in "spike_a victual_" "spike_b hh2_victual_ DB_ROLE_STOCK_OWNER=hh2_pantry_owner DB_ROLE_LABELS_OWNER=hh2_print_owner"; do
		read -r db pfx overrides <<<"$spec"
		vars=(-v pfx="$pfx")
		for o in $overrides; do vars+=(-v "$o"); done
		migrate="${pfx}migrate"; app="${pfx}app"
		echo "--- database $db, DB_ROLE_PREFIX=$pfx${overrides:+, $overrides}"
		"${PSQL[@]}" -p "$port" -U postgres -c "CREATE DATABASE $db"
		"${PSQL[@]}" -p "$port" -U postgres -d "$db" "${vars[@]}" -v db="$db" -f provision.sql
		"${PSQL[@]}" -p "$port" -U "$migrate" -d "$db" "${vars[@]}" -f bind.sql
		binding() { "${PSQL[@]}" -p "$port" -U "$migrate" -d "$db" -tAc "SELECT string_agg(purpose || '=' || role_name, ' ' ORDER BY purpose) FROM victual_auth.role_binding"; }
		bound=$(binding)
		echo "role binding: $bound"
		[ "$(wc -w <<<"$bound")" -eq 9 ] || fail "nine roles bound"
		owner() { sed -nE "s/.*\\b$1=([^ ]+).*/\\1/p" <<<"$bound"; }
		"${PSQL[@]}" -p "$port" -U "$migrate" -d "$db" -f install.sql
		"${PSQL[@]}" -p "$port" -U "$migrate" -d "$db" -f fixture.sql
		"${PSQL[@]}" -p "$port" -U "$app" -d "$db" -f probes.sql 2>&1 | sed 's/^psql:[^:]*:[0-9]*: NOTICE:  //' | grep -v '^$'

		echo '# decision 3: a superuser, the migrating role acting as the owner, and a BYPASSRLS login may not establish (VC005)'
		establish_as() { "${PSQL[@]}" -p "$port" -U "$1" -d "$db" -v ON_ERROR_STOP=0 -c "BEGIN; $2 SELECT victual_auth.establish_session(11);" 2>&1 || true; }
		for who in postgres "$migrate"; do
			setrole=""; [ "$who" = postgres ] || setrole="SET ROLE $(owner auth_owner);"
			out=$(establish_as "$who" "$setrole")
			grep -q 'may not establish' <<<"$out" || fail "$who: $out"
			echo "ok - $who refused: $(grep -o 'session role.*' <<<"$out")"
		done
		"${PSQL[@]}" -p "$port" -U postgres -c "ALTER ROLE $app BYPASSRLS"
		out=$(establish_as "$app" "")
		grep -q 'may not establish' <<<"$out" || fail "$app with BYPASSRLS: $out"
		echo "ok - $app with BYPASSRLS refused: $(grep -o 'session role.*' <<<"$out")"

		echo '# decision 3: the host start check names the cause and refuses readiness'
		"${PSQL[@]}" -p "$port" -U postgres -c "CREATE ROLE ${pfx}intruder LOGIN PASSWORD 'spike'" -c "GRANT CONNECT ON DATABASE $db TO ${pfx}intruder"
		startcheck() { "${PSQL[@]}" -p "$port" -U "$1" -d "$db" -v r_app="$app" -f startcheck.sql; }
		expect_check() {
			local who=$1 want=$2 got; got=$(startcheck "$who")
			grep -q -- "$want" <<<"$got" || fail "start check as $who: $got"
			echo "ok - start check as $who: $got"
		}
		expect_check "$app" 'not ready: session role .* has BYPASSRLS'
		"${PSQL[@]}" -p "$port" -U postgres -c "ALTER ROLE $app NOBYPASSRLS"
		expect_check "$app" '^ready'
		expect_check postgres 'not ready: session role postgres is a superuser'
		expect_check "$migrate" 'not ready: wrong role: .* is not the configured application role'
		"${PSQL[@]}" -p "$port" -U postgres -d "$db" -c "GRANT INSERT ON victual_auth.principal_context TO $app"
		expect_check "$app" 'not ready: wrong role: .* can write the principal context'
		out=$(establish_as "$app" "")
		grep -q 'may not establish' <<<"$out" || fail "$app with INSERT on the context: $out"
		echo "ok - $app holding INSERT on the context table is refused at establishment: $(grep -o 'session role.*' <<<"$out")"
		"${PSQL[@]}" -p "$port" -U postgres -d "$db" -c "REVOKE INSERT ON victual_auth.principal_context FROM $app"
		expect_check "${pfx}intruder" 'not ready: wrong role: .* is not the configured application role'

		echo '# decision 7: the runner stops on a bad binding and changes nothing'
		expect_stop() {
			local want=$1; shift; local out
			if out=$("${PSQL[@]}" -p "$port" -U "$migrate" -d "$db" -v pfx="$pfx" "$@" -f bind.sql 2>&1); then fail "the runner did not stop ($*)"; fi
			grep -q -- "$want" <<<"$out" || fail "runner ($*): $out"
			[ "$(binding)" = "$bound" ] || fail "the binding changed after a refused run"
			echo "ok - runner stops ($*): $(grep -o 'runner: .*' <<<"$out")"
		}
		extra=(); for o in $overrides; do extra+=(-v "$o"); done
		expect_stop 'is not a valid identifier' "${extra[@]}" -v DB_ROLE_CATALOG_OWNER=Catalog-Owner
		expect_stop 'resolve to the same role' "${extra[@]}" -v DB_ROLE_CATALOG_OWNER="$(owner stock_owner)"
		"${PSQL[@]}" -p "$port" -U postgres -c "ALTER ROLE $(owner household_owner) LOGIN"
		expect_stop 'can log in' "${extra[@]}"
		"${PSQL[@]}" -p "$port" -U postgres -c "ALTER ROLE $(owner household_owner) NOLOGIN"
		"${PSQL[@]}" -p "$port" -U postgres -c "ALTER ROLE $(owner access_owner) INHERIT"
		expect_stop 'SUPERUSER, BYPASSRLS, CREATEROLE or INHERIT' "${extra[@]}"
		"${PSQL[@]}" -p "$port" -U postgres -c "ALTER ROLE $(owner access_owner) NOINHERIT"
		# A deliberate rename: the operator renames the events owner; the old configuration
		# stops, the new name stops without the flag, and the flag records it.
		renamed="${pfx%victual_}outbox_owner"
		"${PSQL[@]}" -p "$port" -U postgres -c "ALTER ROLE $(owner events_owner) RENAME TO $renamed"
		expect_stop 'is not provisioned' "${extra[@]}"
		expect_stop 'but the binding records' "${extra[@]}" -v DB_ROLE_EVENTS_OWNER="$renamed"
		"${PSQL[@]}" -p "$port" -U "$migrate" -d "$db" -v pfx="$pfx" "${extra[@]}" -v DB_ROLE_EVENTS_OWNER="$renamed" -v rebind=1 -f bind.sql
		bound=$(binding)
		[ "$(owner events_owner)" = "$renamed" ] || fail "rebind recorded the new name"
		echo "ok - with the rebind flag the binding records events_owner=$renamed"
		got=$("${PSQL[@]}" -p "$port" -U "$app" -d "$db" -tA -c 'BEGIN' -c 'SELECT victual_auth.establish_special_key(26)' \
			-c "SELECT public.attach_render_artifact(9, 'after rename')" -c 'COMMIT' \
			-c "SELECT seen_current_user FROM victual_events.outbox ORDER BY id DESC LIMIT 1")
		[ "$(tail -1 <<<"$got")" = "$renamed" ] || fail "event after rename: $got"
		echo "ok - after the rename the outbox entry point still runs, as $renamed: ownership followed the role"

		"${PSQL[@]}" -p "$port" -U "$migrate" -d "$db" -f recreate.sql
		"${PSQL[@]}" -p "$port" -U "$app" -d "$db" -tA -f recheck.sql
	done

	echo "--- PgBouncer, transaction mode, pool size 1, in front of spike_a"
	docker pull -q edoburu/pgbouncer:latest >/dev/null
	echo "image: $(docker image inspect --format '{{index .RepoDigests 0}}' edoburu/pgbouncer:latest)"
	docker run -d --name "tac-bouncer$v" --network "$NET" -p "$bport:5432" \
		-e DB_HOST="tac-pg$v" -e DB_USER=victual_app -e DB_PASSWORD=spike -e DB_NAME=spike_a \
		-e POOL_MODE=transaction -e DEFAULT_POOL_SIZE=1 -e MAX_CLIENT_CONN=10 -e AUTH_TYPE=scram-sha-256 \
		edoburu/pgbouncer:latest >/dev/null
	until "${PSQL[@]}" -p "$bport" -U victual_app -d spike_a -c 'SELECT 1' >/dev/null 2>&1; do sleep 1; done
	a=$("${PSQL[@]}" -p "$bport" -U victual_app -d spike_a -tA -c 'BEGIN' -c 'SELECT victual_auth.establish_session(11)' \
		-c "SELECT pg_backend_pid() || ' ' || (victual_auth.current_principal()).user_id" -c 'COMMIT' | tr -s '\n' ' ')
	b=$("${PSQL[@]}" -p "$bport" -U victual_app -d spike_a -v ON_ERROR_STOP=0 -tA -c 'BEGIN' -c 'SELECT pg_backend_pid()' \
		-c 'SELECT (victual_auth.current_principal()).user_id' -c 'ROLLBACK' 2>&1 | tr -s '\n' ' ')
	echo "client A (pid, user): $a"
	echo "client B: $b"
	pid_a=$(awk '{print $1}' <<<"$a"); pid_b=$(grep -oE '^ *[0-9]+' <<<"$b" | tr -d ' ')
	if [ "$pid_a" = "$pid_b" ] && grep -q 'no trusted principal' <<<"$b"; then
		echo "ok - same server backend ($pid_a), and client B sees no principal from client A's transaction"
	else fail "pooling probe"; fi

	[ -n "${SKIP_BENCH:-}" ] && continue
	echo "--- read-path cost, ADR-0062's method: pgbench -n -M prepared -c 1 -j 1 -T $BENCH_SECONDS as victual_app over TCP, $BENCH_RUNS interleaved rounds"
	CSV="$OUT/bench-read-pg$v.csv"
	echo "round,scenario,latency_ms,tps" > "$CSV"
	rid="req-$(od -An -N12 -tx1 /dev/urandom | tr -d ' \n')"
	for round in $(seq 1 "$BENCH_RUNS"); do
		"${PSQL[@]}" -p "$port" -U postgres -d spike_a -c 'TRUNCATE victual_auth.principal_context' \
			-c 'VACUUM ANALYZE victual_auth.principal_context, public.notes' >/dev/null
		for s in read-plain read-roundtrip read-prologue read-joint read-separate read-policy; do
			out=$(pgbench -n -M prepared -c 1 -j 1 -T "$BENCH_SECONDS" -p "$port" -U victual_app \
				-D rid="$rid" -D app="victual/$rid" -D sid=11 -f "bench-$s.sql" spike_a 2>&1)
			lat=$(sed -nE 's/^latency average = ([0-9.]+) ms$/\1/p' <<<"$out")
			tps=$(sed -nE 's/^tps = ([0-9.]+) \(without initial connection time\)$/\1/p' <<<"$out")
			[ -n "$lat" ] || { echo "pgbench failed for $s:"; echo "$out"; exit 1; }
			echo "$round,$s,$lat,$tps" >> "$CSV"
		done
		echo "round $round done"
	done
	python3 summarise.py "$CSV"

	echo "--- the 2026-12-01 shapes, pgbench -c 4 -j 2 -T 10, direct connection, as victual_app"
	for s in bench-setting bench-xid bench-establish bench-establish-async; do
		tps=$(pgbench -n -c 4 -j 2 -T 10 -p "$port" -U victual_app -f "$s.sql" spike_a 2>/dev/null | grep -E 'latency average|tps' | tr '\n' ' ')
		echo "$s: $tps"
	done
	"${PSQL[@]}" -p "$port" -U postgres -d spike_a -tAc "SELECT 'context rows left after the benchmark: ' || count(*) FROM victual_auth.principal_context"
done
echo "=== all cases passed on PostgreSQL $VERSIONS"
