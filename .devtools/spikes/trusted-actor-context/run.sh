#!/usr/bin/env bash
# Trusted actor context spike (issue 1179). Starts postgres:15 and postgres:16 in Docker, and
# PgBouncer in transaction mode in front of each. Two databases per server, each provisioned
# with a different role prefix. Everything after provisioning runs as the non-superuser roles.
#
#   .devtools/spikes/trusted-actor-context/run.sh            # both versions
#   VERSIONS=16 .devtools/spikes/trusted-actor-context/run.sh
#
# Needs docker and a psql/pgbench client, 15 or later. Removes its containers on exit.
set -euo pipefail
cd "$(dirname "$0")"
VERSIONS="${VERSIONS:-15 16}"
NET=tac-spike
PSQL=(psql -X -q -v ON_ERROR_STOP=1)
export PGPASSWORD=spike PGHOST=127.0.0.1
cleanup() { for v in $VERSIONS; do docker rm -f "tac-pg$v" "tac-bouncer$v" >/dev/null 2>&1 || true; done; docker network rm "$NET" >/dev/null 2>&1 || true; }
trap '[ -n "${KEEP:-}" ] || cleanup' EXIT
cleanup
docker network create "$NET" >/dev/null

for v in $VERSIONS; do
	port=$((54300 + v)); bport=$((64300 + v))
	echo "=== PostgreSQL $v ==="
	docker run -d --name "tac-pg$v" --network "$NET" -e POSTGRES_PASSWORD=spike -p "$port:5432" "postgres:$v" >/dev/null
	until docker exec "tac-pg$v" pg_isready -U postgres -q 2>/dev/null && "${PSQL[@]}" -p "$port" -U postgres -c 'SELECT 1' >/dev/null 2>&1; do sleep 1; done
	"${PSQL[@]}" -p "$port" -U postgres -tAc 'SELECT version()'

	for spec in spike_a:victual_ spike_b:hh2_victual_; do
		db=${spec%%:*}; pfx=${spec#*:}
		echo "--- database $db, role prefix $pfx"
		"${PSQL[@]}" -p "$port" -U postgres -c "CREATE DATABASE $db"
		"${PSQL[@]}" -p "$port" -U postgres -d "$db" -v pfx="$pfx" -v db="$db" -f provision.sql
		"${PSQL[@]}" -p "$port" -U "${pfx}migrate" -d "$db" -v pfx="$pfx" -f install.sql
		"${PSQL[@]}" -p "$port" -U "${pfx}migrate" -d "$db" -f fixture.sql
		"${PSQL[@]}" -p "$port" -U "${pfx}app" -d "$db" -v pfx="$pfx" -f probes.sql 2>&1 | sed 's/^psql:[^:]*:[0-9]*: NOTICE:  //' | grep -v '^$'
		echo '# a superuser, and the migrating role acting as the owner, may not establish (VC005)'
		for who in postgres "${pfx}migrate"; do
			setrole=""; [ "$who" = postgres ] || setrole="SET ROLE ${pfx}auth_owner;"
			out=$("${PSQL[@]}" -p "$port" -U "$who" -d "$db" -v ON_ERROR_STOP=0 -c "BEGIN; $setrole SELECT victual_auth.establish_session(11);" 2>&1 || true)
			if grep -q 'may not establish' <<<"$out"; then echo "ok - $who refused: $(grep -o 'session role.*' <<<"$out")"; else echo "not ok - $who: $out"; exit 1; fi
		done
		"${PSQL[@]}" -p "$port" -U "${pfx}migrate" -d "$db" -f recreate.sql
		"${PSQL[@]}" -p "$port" -U "${pfx}app" -d "$db" -tA -f recheck.sql
	done

	echo "--- PgBouncer, transaction mode, pool size 1, in front of spike_a"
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
	else echo "not ok - pooling probe"; exit 1; fi

	echo "--- cost, pgbench -c 4 -T 10, direct connection, as victual_app"
	for s in bench-setting bench-xid bench-establish bench-establish-async; do
		tps=$(pgbench -n -c 4 -j 2 -T 10 -p "$port" -U victual_app -f "$s.sql" spike_a 2>/dev/null | grep -E 'latency average|tps' | tr '\n' ' ')
		echo "$s: $tps"
	done
	"${PSQL[@]}" -p "$port" -U postgres -d spike_a -tAc "SELECT 'context rows left after the benchmark: ' || count(*) FROM victual_auth.principal_context"
done
