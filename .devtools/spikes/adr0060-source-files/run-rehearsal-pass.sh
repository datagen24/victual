#!/usr/bin/env bash
#
# ADR-0060 acceptance prerequisite 3, the prototype passes over the rehearsal databases that
# rehearsal.sh left: decision 4's one-transaction mode on a fresh copy of the source, and
# its guarded batches killed and resumed on a copy of the upgraded database. Spike only.
#
#   SUPER_USER=postgres SUPER_PASSWORD=... PGHOST=... PGPORT=... \
#     .devtools/spikes/adr0060-source-files/run-rehearsal-pass.sh <rehearsal out dir>
#
# Needs <out dir>/tree-0292-edited from rehearsal.sh, and the databases it left: adr0060_src,
# the source at migration 288, and adr0060_edited, upgraded with the 0292 edit. Creates and drops adr0060_txn and adr0060_batched.

set -euo pipefail

OUT=$(cd "${1:?rehearsal out dir}" && pwd)
HERE=$(cd "$(dirname "$0")" && pwd)
export PGHOST=${PGHOST:-127.0.0.1} PGPORT=${PGPORT:-5432} PGUSER=${SUPER_USER:?SUPER_USER} PGPASSWORD=${SUPER_PASSWORD:?SUPER_PASSWORD}
export SUPER_USER SUPER_PASSWORD
# Database names start with DB_PREFIX, adr0060_ by default, as rehearsal.sh names them.
DBP=${DB_PREFIX:-adr0060_}
case "$DBP" in adr0060_*) ;; *) echo "refusing: DB_PREFIX must start with adr0060_" >&2; exit 3 ;; esac
log() { printf '%s %s\n' "$(date -u +%H:%M:%S)" "$*" | tee -a "$OUT/rehearsal-pass.log"; }
q() { psql -d "$1" -v ON_ERROR_STOP=1 -At -c "$2"; }
schema_dump() { pg_dump --schema-only "$1" | grep -v -e '^--' -e '^\\restrict' -e '^\\unrestrict' > "$2"; }
php_run() { php ${PHP_PREPEND:+-d auto_prepend_file="$PHP_PREPEND"} -d date.timezone=America/New_York -d memory_limit=1G "$@" 2> >(grep -v upload_max_filesize >&2); }

# --- Decision 4, one transaction: the whole upgrade from 0288 and the cut-over pass ----------

dropdb --if-exists ${DBP}txn
createdb -T ${DBP}src ${DBP}txn
mkdir -p "$OUT/data-${DBP}txn"
cat > "$OUT/data-${DBP}txn/config.php" <<PHPCONFIG
<?php
Setting('DB_DRIVER', 'pgsql');
Setting('DB_HOST', '$PGHOST');
Setting('DB_PORT', $PGPORT);
Setting('DB_NAME', '${DBP}txn');
Setting('DB_USER', '$PGUSER');
Setting('DB_PASSWORD', getenv('PGPASSWORD'));
PHPCONFIG
log "one transaction: upgrade-one-txn.php against a copy of the source, with the 0292 edit"
VICTUAL_DATAPATH="$OUT/data-${DBP}txn" php_run "$HERE/upgrade-one-txn.php" --app="$OUT/tree-0292-edited" | tee -a "$OUT/rehearsal-pass.log"
dropdb ${DBP}txn

# --- Lock counts on the upgraded rehearsal database, where stock_log has rows ----------------

log "locks.php on ${DBP}edited, the upgraded rehearsal database"
SPIKE_DB=${DBP}edited SPIKE_CONNECT_AS=super php_run "$HERE/locks.php" | tee -a "$OUT/rehearsal-pass.log"

# --- Decision 4, guarded batches, killed and resumed ------------------------------------------

dropdb --if-exists ${DBP}batched
createdb -T ${DBP}edited ${DBP}batched
export SPIKE_DB=${DBP}batched
schema_dump ${DBP}batched "$OUT/batched-schema-before.sql"
before_caches=$(q ${DBP}batched "SELECT md5(string_agg((to_jsonb(t) - 'id')::text, E'\n' ORDER BY (to_jsonb(t) - 'id')::text)) FROM cache__products_average_price t")
php_run "$HERE/batched.php" --snapshot="$OUT/managed-objects.json" | tee -a "$OUT/rehearsal-pass.log"
php_run "$HERE/batched.php" --middleware | tee -a "$OUT/rehearsal-pass.log"

log "batched: first run, killed inside batch 5"
# php itself in the background, not php_run, so that $! is the PHP process the kill must hit.
php ${PHP_PREPEND:+-d auto_prepend_file="$PHP_PREPEND"} -d memory_limit=1G "$HERE/batched.php" --release=spike-r1 \
	--files="$OUT/managed-objects.json" --kill-in-batch=5 > "$OUT/batched-run1.txt" 2>&1 &
pid=$!
for _ in $(seq 1 600); do
	grep -q KILL-POINT "$OUT/batched-run1.txt" && break
	sleep 0.2
done
grep -q KILL-POINT "$OUT/batched-run1.txt" || { log "no KILL-POINT reached"; cat "$OUT/batched-run1.txt"; exit 1; }
victim=$(ps -o comm= -p $pid)
kill -9 $pid
wait $pid 2>/dev/null || true
cat "$OUT/batched-run1.txt" | tee -a "$OUT/rehearsal-pass.log"
log "batched: PHP process $pid ($victim) killed with SIGKILL inside batch 5"
sleep 1
log "batched: after the kill: $(q ${DBP}batched "SELECT format('release row %s; backends still in the killed transaction: %s', coalesce((SELECT release || ' step ' || step FROM spike_schema_release), 'absent'), (SELECT count(*) FROM pg_stat_activity WHERE datname = '${DBP}batched' AND state LIKE 'idle in transaction%'))")"
php_run "$HERE/batched.php" --middleware | tee -a "$OUT/rehearsal-pass.log"
set +e
log "batched: a read of products_last_purchased, a view of the killed batch, in the guarded state: $(q ${DBP}batched 'SELECT count(*) FROM products_last_purchased' 2>&1 | head -1)"
set -e

log "batched: second run, resuming"
php_run "$HERE/batched.php" --release=spike-r1 --files="$OUT/managed-objects.json" | tee -a "$OUT/rehearsal-pass.log"
php_run "$HERE/batched.php" --middleware | tee -a "$OUT/rehearsal-pass.log"

schema_dump ${DBP}batched "$OUT/batched-schema-after.sql"
# The prototype's own two tables are the only expected difference.
status=0
if diff -B <(sed '/^CREATE TABLE public.spike_schema/,/^);/d' "$OUT/batched-schema-before.sql" | grep -v spike_schema) \
        <(sed '/^CREATE TABLE public.spike_schema/,/^);/d' "$OUT/batched-schema-after.sql" | grep -v spike_schema) > "$OUT/batched-schema.diff"; then
	log "batched: normalised schema after the resumed release is identical to the schema before it, apart from the prototype's own tables"
else
	log "batched: schema differs after the resumed release:"
	head -40 "$OUT/batched-schema.diff" | tee -a "$OUT/rehearsal-pass.log"
	status=1
fi
after_caches=$(q ${DBP}batched "SELECT md5(string_agg((to_jsonb(t) - 'id')::text, E'\n' ORDER BY (to_jsonb(t) - 'id')::text)) FROM cache__products_average_price t")
log "batched: cache__products_average_price by content before $before_caches, after $after_caches"
[ "$before_caches" = "$after_caches" ] || status=1
log "rehearsal pass prototypes $([ $status -eq 0 ] && echo PASSED || echo FAILED)"
exit $status
