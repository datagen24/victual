#!/usr/bin/env bash
#
# Kills a batched release twice while the application runs, finishes it, and compares the result
# with the same release in one transaction (ADR-0060 acceptance prerequisite 3). See README.md.
#
#   interrupt.sh <source database> <out dir>
#
# <source database> is rehearse.sh's, at migration 288.
#
#   1. SIGKILL while the second migration's batch is open, after earlier batches have committed.
#   2. SIGKILL while the last batch is open, when every migration number and every file already
#      match, so that only the release's own row says the database may not be served.
#
# A lock this script holds stops the runner at each point, so neither depends on timing.

set -euo pipefail

SRC=${1:?source database}
OUT=$(mkdir -p "${2:?out dir}" && cd "$2" && pwd)
. "$(dirname "$0")/lib.sh"
status=0
check() { # <description> <expected> <actual>
	if [ "$2" = "$3" ]; then log "ok: $1 ($3)"; else log "FAILED: $1: expected '$2', got '$3'"; status=1; fi
}

NEXT="$OUT/next-release"
rm -rf "$NEXT" "$OUT"/lock-* "$OUT/stop-probing"
FIRST=$("$HERE/next-release.sh" "$NEXT")
WHOLE=rehearsal1157_whole
BATCHED=rehearsal1157_batched
PORT=${REHEARSAL_HTTP_PORT:-8397}
PROBES="$OUT/probes.txt"
: > "$PROBES"

pids=()
cleanup() { for pid in "${pids[@]}"; do kill "$pid" 2> /dev/null || true; done; wait 2> /dev/null || true; }
trap cleanup EXIT

# --- One transaction --------------------------------------------------------------------------

copy_of "$SRC" $WHOLE
start=$(now)
php_at "$NEXT" $WHOLE bin/victual-migrate > "$OUT/migrate-whole.txt" 2>&1 || { cat "$OUT/migrate-whole.txt"; exit 1; }
log "one transaction: $(since "$start") s; $(grep '^mode:' "$OUT/migrate-whole.txt")"
check 'the unforced run chose one transaction' 1 "$(grep -c '^mode: one transaction' "$OUT/migrate-whole.txt")"

# --- The application on the database that is about to be upgraded -----------------------------

copy_of "$SRC" $BATCHED
mkdir -p "$OUT/app-data/viewcache"
(
	cd "$NEXT"
	export VICTUAL_DATAPATH="$OUT/app-data" VICTUAL_DB_DRIVER=pgsql VICTUAL_DB_HOST=$PGHOST VICTUAL_DB_PORT=$PGPORT VICTUAL_DB_NAME=$BATCHED
	export VICTUAL_DB_USER=victual_app VICTUAL_DB_PASSWORD=$APP_PASSWORD
	exec php -d date.timezone=$ZONE -d display_errors=stderr -S "127.0.0.1:$PORT" -t public public/index.php > "$OUT/app.log" 2>&1
) &
pids+=($!)

phase() { echo "$1" > "$OUT/phase"; }
phase before
for _ in $(seq 1 100); do curl -s -o /dev/null "http://127.0.0.1:$PORT/login" && break; sleep 0.1; done
(
	while [ ! -e "$OUT/stop-probing" ]; do
		at=$(cat "$OUT/phase")
		: > "$OUT/probe-body"
		code=$(curl -s -o "$OUT/probe-body" -w '%{http_code}' --max-time 10 "http://127.0.0.1:$PORT/login" || true)
		# A request that a change of phase overlaps belongs to neither.
		[ "$at" = "$(cat "$OUT/phase")" ] || continue
		reason=other
		grep -q 'part-way through an upgrade' "$OUT/probe-body" && reason=release-in-progress
		grep -q 'does not match this code' "$OUT/probe-body" && reason=schema-mismatch
		[ "$code" = 200 ] && reason=served
		echo "$at $code $reason" >> "$PROBES"
		sleep 0.05
	done
) &
prober=$!
pids+=($prober)

wait_for() { # <description> <SQL that answers t>
	for _ in $(seq 1 1200); do
		[ "$(q $BATCHED "$2")" = t ] && return 0
		sleep 0.1
	done
	log "FAILED: gave up waiting for $1"
	exit 1
}

# Starts the migration behind a lock and kills it, with SIGKILL, once it waits for that lock.
kill_at() { # <name> <lock statement> <condition on pg_locks>
	mkfifo "$OUT/lock-$1"
	psql -X -q -d $BATCHED < "$OUT/lock-$1" > /dev/null &
	local locker=$!
	exec 9> "$OUT/lock-$1"
	echo "BEGIN; $2;" >&9
	wait_for 'the lock' "SELECT EXISTS (SELECT 1 FROM pg_locks WHERE $3 AND granted)"

	mkdir -p "$OUT/data-$BATCHED"
	cp "$OUT/data-$WHOLE/config.php" "$OUT/data-$BATCHED/config.php"
	(cd "$NEXT" && REHEARSAL_DB=$BATCHED VICTUAL_DATAPATH="$OUT/data-$BATCHED" exec php -d date.timezone=$ZONE bin/victual-migrate --batched) > "$OUT/migrate-$1.txt" 2>&1 &
	local migration=$!
	wait_for 'the migration to wait' "SELECT EXISTS (SELECT 1 FROM pg_locks WHERE $3 AND NOT granted)"
	log "$1: the open transaction holds $(q $BATCHED "SELECT count(*) FROM pg_locks WHERE pid = (SELECT pid FROM pg_locks WHERE $3 AND NOT granted LIMIT 1)") locks; committed migrations end at $(q $BATCHED 'SELECT max(migration) FROM migrations')"
	# Long enough for the probes to see this state, with the transaction open.
	sleep 2
	kill -KILL $migration
	set +e; wait $migration 2> /dev/null; local code=$?; set -e
	check "$1: the migration process ended by SIGKILL" 137 $code
	echo 'ROLLBACK;' >&9
	exec 9>&-
	wait $locker || true
	wait_for 'the killed session to end' "SELECT NOT EXISTS (SELECT 1 FROM pg_stat_activity WHERE datname = '$BATCHED' AND usename = 'victual_migrate')"
}
probe_for() { phase "$1"; sleep 3; }

sleep 2

# --- The first kill: the second migration is open -------------------------------------------

phase first-run
kill_at first 'SELECT pg_advisory_xact_lock(1157)' "locktype = 'advisory' AND objid = 1157 AND database = (SELECT oid FROM pg_database WHERE datname = current_database())"
check 'after the first kill, the committed migrations end at the last whole batch' "$FIRST" "$(q $BATCHED 'SELECT max(migration) FROM migrations')"
check 'after the first kill, nothing of the second migration is left' 0 "$(q $BATCHED "SELECT count(*) FROM pg_attribute WHERE attrelid = 'products'::regclass AND attname = 'rehearsal_grade'")"
check 'after the first kill, the views its batch dropped are back' "$(ls "$NEXT/db/pgsql/schema/views" | wc -l)" "$(q $BATCHED "SELECT count(*) FROM pg_views WHERE schemaname = 'public'")"
check 'after the first kill, the release row is there' 1 "$(q $BATCHED 'SELECT count(*) FROM schema_release')"
probe_for after-first-kill

# --- The second kill: the last batch is open --------------------------------------------------

phase second-run
# Every run brings this table's rows up to date, after the managed files and before the release row goes.
kill_at second 'LOCK TABLE user_settings_defaults IN SHARE MODE' "relation = to_regclass('public.user_settings_defaults') AND mode IN ('ShareLock', 'RowExclusiveLock')"
check 'the second run resumed after the last committed batch' "batch committed: migration $((FIRST + 1)) and the managed objects" "$(grep -m1 '^batch committed' "$OUT/migrate-second.txt")"
check 'after the second kill, every migration number matches' $((FIRST + 2)) "$(q $BATCHED 'SELECT max(migration) FROM migrations')"
php_at "$NEXT" $BATCHED bin/victual-migrate --status > "$OUT/status-marker-only.txt" 2>&1
check 'after the second kill, the files match as well' 'Files match: yes' "$(grep '^Files match' "$OUT/status-marker-only.txt")"
check 'after the second kill, the release row is there' 1 "$(q $BATCHED 'SELECT count(*) FROM schema_release')"
probe_for marker-only

# --- The last run ------------------------------------------------------------------------------

phase last-run
start=$(now)
php_at "$NEXT" $BATCHED bin/victual-migrate > "$OUT/migrate-last.txt" 2>&1 || { cat "$OUT/migrate-last.txt"; exit 1; }
log "last run: $(since "$start") s; $(grep '^mode:' "$OUT/migrate-last.txt")"
check 'the release row is gone' 0 "$(q $BATCHED 'SELECT count(*) FROM schema_release')"
probe_for after
touch "$OUT/stop-probing"
wait $prober

log 'probes of /login, as phase, status, reason and count:'
sort "$PROBES" | uniq -c | awk '{ print "  " $2, $3, $4, $1 }' | tee -a "$OUT/rehearsal.log"
for at in first-run after-first-kill second-run marker-only; do
	total=$(grep -c "^$at " "$PROBES" || true)
	check "every probe during $at got 503 from the schema check" "$total" "$(grep -cE "^$at 503 (release-in-progress|schema-mismatch)$" "$PROBES" || true)"
	[ "$total" -ge 10 ] || { log "FAILED: only $total probes during $at"; status=1; }
done
check 'with only the release row left, it is the reason given' "$(grep -c '^marker-only ' "$PROBES")" "$(grep -c '^marker-only 503 release-in-progress$' "$PROBES" || true)"
served=$(grep -c '^after ' "$PROBES" || true)
[ "$served" -ge 10 ] || { log "FAILED: only $served probes after the release"; status=1; }
check 'every probe after the release was served' "$served" "$(grep -c '^after 200 served$' "$PROBES" || true)"

# --- The two databases are the same --------------------------------------------------------------
#
# snapshot.php reads every table of schema public. Only the times at which this rehearsal itself
# ran are removed, by column, and the two lines below print which.

for db in $WHOLE $BATCHED; do
	schema_dump $db "$OUT/schema-$db.sql"
	snapshot $db "$OUT/data-$db.json"
	q $db 'SELECT purpose, role_name FROM victual_auth.role_binding ORDER BY 1' > "$OUT/binding-$db.txt"
	q $db "SELECT defaclrole::regrole, defaclnamespace::regnamespace, defaclobjtype, defaclacl FROM pg_default_acl ORDER BY 1, 2, 3" >> "$OUT/binding-$db.txt"
done
cmp "$OUT/schema-$WHOLE.sql" "$OUT/schema-$BATCHED.sql" && log "ok: schema, owners and privileges are identical, $(wc -l < "$OUT/schema-$WHOLE.sql") lines" || { log 'FAILED: the schemas differ'; status=1; }
cmp "$OUT/binding-$WHOLE.txt" "$OUT/binding-$BATCHED.txt" && log 'ok: role binding and default privileges are identical' || { log 'FAILED: role binding or default privileges differ'; status=1; }
if python3 "$HERE/compare_data.py" "$OUT/data-$WHOLE.json" "$OUT/data-$BATCHED.json" | tee -a "$OUT/rehearsal.log"; [ "${PIPESTATUS[0]}" -ne 0 ]; then status=1; fi

log "interruption rehearsal $([ $status -eq 0 ] && echo PASSED || echo FAILED)"
exit $status
