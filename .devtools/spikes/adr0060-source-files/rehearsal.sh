#!/usr/bin/env bash
#
# ADR-0060 acceptance prerequisite 3, the parts that run without issue 1157's implementation.
# Spike only. It runs on a PostgreSQL server reached through PGHOST and PGPORT, as a superuser,
# the way .devtools/pgsql/upgrade-rehearsal/rehearse.sh runs as the container's superuser.
#
#   SUPER_USER=postgres SUPER_PASSWORD=... PGHOST=127.0.0.1 PGPORT=5432 \
#   LEDGER_PRODUCTS=80 LEDGER_DAYS=1000 \
#     .devtools/spikes/adr0060-source-files/rehearsal.sh <v0.2.0-MVP tree> <out dir>
#
# <v0.2.0-MVP tree> is `git worktree add <dir> v0.2.0-MVP` with `composer install` run in it.
# PHP_PREPEND names an auto_prepend_file for PHP below 8.4 (a PDO\Pgsql shim); CI leaves it
# unset. Only databases named adr0060_* are created or dropped.
#
# What it does, in order:
#
# 1. Builds the source database at migration 288 with the v0.2.0-MVP code: the upgrade
#    rehearsal's own generate.php fixture, then a larger ledger from this tree's
#    .devtools/pgsql/ledger-generator.php run against the v0.2.0-MVP code.
#    - The generator's cache triggers are off while it runs (its header says why), so the two
#      price caches are refilled afterwards from their views, as migration 0316 does.
#    - At migration 288, stock_edited_entries is 0267's definition, quadratic in stock_log, and
#      StockService reads it on most bookings through uihelper_product_details. Generating a
#      large ledger under it does not finish. The script replaces the view with 0302's
#      definition while the generator runs and restores 0267's text afterwards. 0302 returns
#      the same rows (its header; pgTAP 028). The schema dump before the swap and after the
#      restore must be identical, and the script stops if it is not.
#    - ledger-generator.php reads ids with lastInsertId(). At migration 288 a trigger on
#      products inserts into another table, so lastInsertId() returns that table's id. The
#      copy run against v0.2.0-MVP reads ids with RETURNING instead. The copy is in the out
#      directory.
# 2. Upgrades two copies of the source with bin/victual-migrate: the tree as it is, and a
#    copy whose migrations/0292.pgsql.sql lacks the line `SELECT reconcile_stock_log_cache();`
#    (ADR-0060 decision 5, answered question 5). Times each.
# 3. Compares the two upgraded databases: the normalised schema dump, the two price caches by
#    content, and every other table row by row.
#
# REHEARSAL_COMPARE_ONLY=1 repeats step 3 alone on the databases an earlier run left.
#
# The prototype passes that need an upgraded database (upgrade-one-txn.php, batched.php) run
# after this, from run-rehearsal-pass.sh.

set -euo pipefail

SOURCE=$(cd "${1:?v0.2.0-MVP tree}" && pwd)
OUT=$(mkdir -p "${2:?out dir}" && cd "$2" && pwd)
HERE=$(cd "$(dirname "$0")" && pwd)
TARGET=$(cd "$HERE/../../.." && pwd)
PRODUCTS=${LEDGER_PRODUCTS:-80}
DAYS=${LEDGER_DAYS:-1000}
ZONE=America/New_York
export PGHOST=${PGHOST:-127.0.0.1} PGPORT=${PGPORT:-5432} PGUSER=${SUPER_USER:?SUPER_USER} PGPASSWORD=${SUPER_PASSWORD:?SUPER_PASSWORD}

log() { printf '%s %s\n' "$(date -u +%H:%M:%S)" "$*" | tee -a "$OUT/rehearsal.log"; }
q() { psql -d "$1" -v ON_ERROR_STOP=1 -At -c "$2"; }
now() { date +%s.%N; }
since() { python3 -c "import sys; print(f'{float(sys.argv[2]) - float(sys.argv[1]):.2f}')" "$1" "$(now)"; }
fresh() {
	case "$1" in adr0060_*) ;; *) echo "refusing to touch $1" >&2; exit 3 ;; esac
	dropdb --if-exists "$1"
	createdb "$1"
}

# php against tree $1 and database $2; the rest is the command line.
php_at() {
	local tree=$1 db=$2
	shift 2
	mkdir -p "$OUT/data-$db"
	cat > "$OUT/data-$db/config.php" <<-PHPCONFIG
		<?php
		Setting('DB_DRIVER', 'pgsql');
		Setting('DB_HOST', '$PGHOST');
		Setting('DB_PORT', $PGPORT);
		Setting('DB_NAME', '$db');
		Setting('DB_USER', '$PGUSER');
		Setting('DB_PASSWORD', getenv('PGPASSWORD'));
	PHPCONFIG
	(cd "$tree" && VICTUAL_DATAPATH="$OUT/data-$db" VICTUAL_BOOTSTRAP_ADMIN_PASSWORD=rehearsal-admin-0060 \
		php ${PHP_PREPEND:+-d auto_prepend_file="$PHP_PREPEND"} -d date.timezone=$ZONE -d display_errors=stderr \
		-d memory_limit=1G "$@") 2> >(grep -v upload_max_filesize >&2)
}

schema_dump() {
	# The comparison ADR-0060 decision 8 names: -- comment lines and the per-run \restrict and
	# \unrestrict lines removed.
	pg_dump --schema-only "$1" | grep -v -e '^--' -e '^\\restrict' -e '^\\unrestrict' > "$2"
}

log "postgres: $(q postgres 'SELECT version()')"
log "settings: max_connections=$(q postgres 'SHOW max_connections') max_locks_per_transaction=$(q postgres 'SHOW max_locks_per_transaction') statement_timeout=$(q postgres 'SHOW statement_timeout')"
log "source: $(git -C "$SOURCE" describe --tags --always) $(git -C "$SOURCE" rev-parse HEAD)"
log "target: $(git -C "$TARGET" rev-parse HEAD)$(git -C "$TARGET" diff --quiet HEAD -- . ':!.devtools/spikes' || echo ' (with uncommitted changes)')"
log "php: $(php -r 'echo PHP_VERSION;')${PHP_PREPEND:+ with $PHP_PREPEND}; ledger: $PRODUCTS products, $DAYS days"

# REHEARSAL_COMPARE_ONLY=1 skips steps 1 and 2 and compares the databases an earlier run left,
# with the cutoff it recorded in <out dir>/cutoff.txt.
SRC=adr0060_src
# REHEARSAL_SKIP_SOURCE=1 keeps the adr0060_src an earlier run built, and REHEARSAL_VARIANTS
# (default "unedited edited") names the upgrades step 2 runs again; the cutoff then comes from
# <out dir>/cutoff.txt when it exists.
if [ "${REHEARSAL_COMPARE_ONLY:-}" != 1 ]; then
if [ "${REHEARSAL_SKIP_SOURCE:-}" != 1 ]; then

# --- 1. The source database ---------------------------------------------------------------

fresh $SRC
php_at "$SOURCE" $SRC bin/victual-migrate --quiet
php_at "$SOURCE" $SRC "$TARGET/.devtools/pgsql/upgrade-rehearsal/generate.php" --app="$SOURCE" --manifest="$OUT/manifest.json"
log "$SRC: generate.php fixture at migration $(q $SRC 'SELECT max(migration) FROM migrations'), $(q $SRC 'SELECT count(*) FROM stock_log') stock_log rows"

original_view=$(q $SRC "SELECT pg_get_viewdef('stock_edited_entries'::regclass)")
schema_dump $SRC "$OUT/source-schema-before-swap.sql"
awk '/^CREATE OR REPLACE VIEW stock_edited_entries AS/ {on = 1} on {print} on && /;$/ {exit}' \
	"$TARGET/migrations/0302.pgsql.sql" > "$OUT/stock_edited_entries-0302.sql"
psql -d $SRC -v ON_ERROR_STOP=1 -q -f "$OUT/stock_edited_entries-0302.sql"

cp "$TARGET/.devtools/pgsql/ledger-generator.php" "$OUT/ledger-generator-v020.php"
python3 - "$OUT/ledger-generator-v020.php" <<'PYTHON'
import sys
path = sys.argv[1]
text = open(path).read()
pairs = [
	("""$db->exec("INSERT INTO quantity_units (name, name_plural) VALUES ('{$tag}-unit', '{$tag}-units')");
	$quId = (int)$db->lastInsertId();""",
	 """$quId = (int)$db->query("INSERT INTO quantity_units (name, name_plural) VALUES ('{$tag}-unit', '{$tag}-units') RETURNING id")->fetchColumn();"""),
	("""$db->exec("INSERT INTO locations (name) VALUES ('{$tag}-{$name}')");
		$locationIds[] = (int)$db->lastInsertId();""",
	 """$locationIds[] = (int)$db->query("INSERT INTO locations (name) VALUES ('{$tag}-{$name}') RETURNING id")->fetchColumn();"""),
	("""$db->exec("INSERT INTO shopping_locations (name) VALUES ('{$tag}-{$name}')");
		$shoppingLocationIds[] = (int)$db->lastInsertId();""",
	 """$shoppingLocationIds[] = (int)$db->query("INSERT INTO shopping_locations (name) VALUES ('{$tag}-{$name}') RETURNING id")->fetchColumn();"""),
	("qu_id_price) VALUES (?, ?, ?, ?, ?, ?)');", "qu_id_price) VALUES (?, ?, ?, ?, ?, ?) RETURNING id');"),
	("'id' => (int)$db->lastInsertId(),", "'id' => (int)$insertProduct->fetchColumn(),"),
	# It is run from the source tree, so its includes resolve there.
	("__DIR__ . '/../../", "getenv('LEDGER_APP') . '/"),
]
for old, new in pairs:
	if old not in text:
		sys.exit(f"ledger-generator.php changed: {old[:60]!r} not found")
	text = text.replace(old, new)
if 'lastInsertId' in text:
	sys.exit('ledger-generator.php still calls lastInsertId()')
open(path, 'w').write(text)
PYTHON

start=$(now)
LEDGER_APP="$SOURCE" PGOPTIONS='-c synchronous_commit=off' \
	php_at "$SOURCE" $SRC "$OUT/ledger-generator-v020.php" --products="$PRODUCTS" --days="$DAYS" | tee -a "$OUT/rehearsal.log"
log "$SRC: ledger generated in $(since "$start") s"

q $SRC "CREATE OR REPLACE VIEW stock_edited_entries AS $original_view" > /dev/null
schema_dump $SRC "$OUT/source-schema-after-restore.sql"
if cmp -s "$OUT/source-schema-before-swap.sql" "$OUT/source-schema-after-restore.sql"; then
	log "$SRC: schema after restoring 0267's stock_edited_entries is identical to the schema before the swap"
else
	log "$SRC: schema differs after the restore; stopping"
	diff "$OUT/source-schema-before-swap.sql" "$OUT/source-schema-after-restore.sql" | head -40
	exit 1
fi

start=$(now)
psql -d $SRC -v ON_ERROR_STOP=1 -q <<-'SQL'
	BEGIN;
	DELETE FROM cache__products_average_price;
	INSERT INTO cache__products_average_price (product_id, price)
	SELECT product_id, price FROM products_average_price;
	DELETE FROM cache__products_last_purchased;
	INSERT INTO cache__products_last_purchased (product_id, amount, best_before_date, purchased_date, price, location_id, shopping_location_id)
	SELECT product_id, amount, best_before_date, purchased_date, price, location_id, shopping_location_id FROM products_last_purchased;
	COMMIT;
	VACUUM ANALYZE;
SQL
log "$SRC: price caches refilled under 0267's stock_edited_entries in $(since "$start") s"
log "$SRC: $(q $SRC "SELECT format('stock_log=%s stock=%s products_with_ledger=%s products=%s cache_avg=%s cache_last=%s', (SELECT count(*) FROM stock_log), (SELECT count(*) FROM stock), (SELECT count(DISTINCT product_id) FROM stock_log), (SELECT count(*) FROM products), (SELECT count(*) FROM cache__products_average_price), (SELECT count(*) FROM cache__products_last_purchased))")"
else
	log "$SRC: kept from an earlier run: $(q $SRC "SELECT format('stock_log=%s products=%s', (SELECT count(*) FROM stock_log), (SELECT count(*) FROM products))")"
fi
# The upgrades start from template copies of the source. A dump and restore would need a
# pg_dump no newer than the server: pg_dump 17 writes SET transaction_timeout, which 15 and 16
# refuse.

# --- 2. The two upgrades ------------------------------------------------------------------

EDITED="$OUT/tree-0292-edited"
rm -rf "$EDITED"
git -C "$TARGET" worktree prune
git -C "$TARGET" worktree add --detach "$EDITED" HEAD > /dev/null 2>&1
# A hard-linked copy, not a symbolic link: Composer's autoloader resolves the application's
# classes relative to the real path of packages/, so through a link DatabaseMigrationService
# would load from this tree and read this tree's migrations/.
cp -al "$TARGET/packages" "$EDITED/packages"
loaded=$(cd "$EDITED" && php -r 'require "packages/autoload.php"; echo (new ReflectionClass(Victual\Services\DatabaseMigrationService::class))->getFileName();')
case "$loaded" in "$EDITED"/*) log "edited tree: DatabaseMigrationService loads from $loaded" ;;
	*) log "edited tree: DatabaseMigrationService loads from $loaded, outside $EDITED; stopping"; exit 1 ;; esac
grep -n -x 'SELECT reconcile_stock_log_cache();' "$EDITED/migrations/0292.pgsql.sql" | tee "$OUT/0292-edit.txt"
sed -i '/^SELECT reconcile_stock_log_cache();$/d' "$EDITED/migrations/0292.pgsql.sql"
git -C "$EDITED" diff --stat | tee -a "$OUT/0292-edit.txt"
[ "$(git -C "$EDITED" diff --numstat | awk '{print $1 "+" $2 "-" $3}')" = "0+1-migrations/0292.pgsql.sql" ] \
	|| { log "the 0292 edit is not exactly one removed line"; exit 1; }

# A whole second, two seconds after the source was finished: migrations stamps
# execution_time_timestamp with date_trunc('second', ...), so a cutoff inside a second would
# leave that second's stamps unmasked.
if [ "${REHEARSAL_SKIP_SOURCE:-}" = 1 ] && [ -s "$OUT/cutoff.txt" ]; then
	CUTOFF=$(cat "$OUT/cutoff.txt")
else
	sleep 2
	CUTOFF=$(q postgres "SELECT date_trunc('second', now())")
	echo "$CUTOFF" > "$OUT/cutoff.txt"
fi
log "upgrade-clock cutoff: $CUTOFF"
for variant in ${REHEARSAL_VARIANTS:-unedited edited}; do
	db=adr0060_$variant
	tree=$TARGET
	[ $variant = edited ] && tree=$EDITED
	dropdb --if-exists $db
	createdb -T $SRC $db
	set +e
	start=$(now)
	php_at "$tree" $db bin/victual-migrate > "$OUT/migrate-$variant.txt" 2>&1
	rc=$?
	elapsed=$(since "$start")
	set -e
	log "$variant: bin/victual-migrate exit $rc in $elapsed s, now at migration $(q $db 'SELECT max(migration) FROM migrations')"
	echo "$elapsed" > "$OUT/elapsed-$variant.txt"
	[ $rc -eq 0 ] || exit 1
done

else
	CUTOFF=$(cat "$OUT/cutoff.txt")
	log "compare only: upgrade-clock cutoff $CUTOFF from $OUT/cutoff.txt"
fi

# --- 3. The comparison --------------------------------------------------------------------

schema_dump adr0060_unedited "$OUT/schema-unedited.sql"
schema_dump adr0060_edited "$OUT/schema-edited.sql"
if cmp -s "$OUT/schema-unedited.sql" "$OUT/schema-edited.sql"; then
	log "catalog: normalised schema dumps identical ($(wc -l < "$OUT/schema-edited.sql") lines)"
else
	log "catalog: schema dumps DIFFER"
	diff "$OUT/schema-unedited.sql" "$OUT/schema-edited.sql" | head -40 | tee -a "$OUT/rehearsal.log"
	status=1
fi

# Each table as a sorted list of its rows as JSON. Three kinds of value are normalised, and
# the count of masked timestamps is printed per table:
# - a timestamp at or after $CUTOFF, before which the source was finished. Those are stamped
#   from the clock by the upgrade itself (migrations.execution_time_timestamp, the
#   row_created_timestamp of rows a migration inserts, system_db_changed_time), and the two
#   upgrades ran at different moments. Every value the source carried is older.
# - the identity id of the tables compared by content: the two price caches, which the
#   unedited run rebuilds once more, and stock_booking_lots, whose backfill in migration 0304
#   inserts without ORDER BY, so the ids follow the plan.
# - in those tables, every number, to 12 significant digits, as the upgrade rehearsal's
#   verify.py compares the caches. An average summed in a different order can differ in its
#   last bit. The exact differences are printed below.
compare_tables() {
differ=0
same=0
while IFS='|' read -r table tscols; do
	drop="'{}'::text[]"
	digits=false
	case "$table" in cache__products_*|stock_booking_lots) drop="ARRAY['id']"; digits=true ;; esac
	expr="SELECT md5(coalesce(string_agg(r, E'\\n' ORDER BY r), '')), count(*), coalesce(sum(m), 0) FROM (
		SELECT (SELECT jsonb_object_agg(e.key, CASE WHEN e.key = ANY('{$tscols}'::text[]) AND e.value <> 'null'::jsonb
		                                            AND (e.value #>> '{}')::timestamptz >= '$CUTOFF' THEN '\"upgrade clock\"'::jsonb
		                                            WHEN $digits AND jsonb_typeof(e.value) = 'number'
		                                            THEN to_jsonb(to_char((e.value #>> '{}')::float8, '9.99999999999EEEE'))
		                                            ELSE e.value END)
		        FROM jsonb_each(to_jsonb(t) - $drop) e)::text AS r,
		       (SELECT count(*) FROM jsonb_each(to_jsonb(t)) e WHERE e.key = ANY('{$tscols}'::text[]) AND e.value <> 'null'::jsonb
		                                                          AND (e.value #>> '{}')::timestamptz >= '$CUTOFF') AS m
		FROM \"$table\" t) s"
	a=$(q "$1" "$expr")
	b=$(q "$2" "$expr")
	if [ "$a" = "$b" ]; then
		same=$((same + 1))
		IFS='|' read -r hash rows masked <<< "$a"
		if [ "$digits" = true ]; then log "table $table (by content, id left out, numbers to 12 significant digits): identical, $rows rows, md5 $hash"; fi
		if [ "$masked" -gt 0 ]; then log "table $table: identical, $rows rows, $masked upgrade-clock values masked"; fi
	else
		differ=$((differ + 1))
		log "table $table: differs (unedited $a, edited $b)"
	fi
done < <(q adr0060_unedited "SELECT c.relname, coalesce((SELECT string_agg(a.attname, ',') FROM pg_attribute a
	WHERE a.attrelid = c.oid AND a.attnum > 0 AND NOT a.attisdropped
	AND a.atttypid IN ('timestamp'::regtype, 'timestamptz'::regtype)), '')
	FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
	WHERE n.nspname = 'public' AND c.relkind = 'r' ORDER BY 1")
}
status=${status:-0}
compare_tables adr0060_unedited adr0060_edited
log "tables: $same identical, $differ differ"
[ $differ -eq 0 ] || status=1

# The exact differences that the 12-digit comparison absorbs, so the record states them.
for table in cache__products_average_price cache__products_last_purchased; do
	for db in adr0060_unedited adr0060_edited; do
		q $db "SELECT product_id, price FROM $table ORDER BY product_id" > "$OUT/$table-$db.txt"
	done
	log "exact: $table: $(python3 - "$OUT/$table-adr0060_unedited.txt" "$OUT/$table-adr0060_edited.txt" <<-'PYTHON'
		import sys
		a = dict(l.strip().split('|') for l in open(sys.argv[1]) if l.strip())
		b = dict(l.strip().split('|') for l in open(sys.argv[2]) if l.strip())
		diff = [k for k in a if a[k] != b.get(k)]
		rel = max((abs(float(a[k]) - float(b[k])) / max(abs(float(a[k])), 1e-300) for k in diff if a[k] and b.get(k)), default=0.0)
		print(f"{len(a)} prices, {len(diff)} differ in their exact text, the same product ids: {set(a) == set(b)}, largest relative difference {rel:.3g}")
		PYTHON
	)"
done
for db in adr0060_unedited adr0060_edited; do
	q $db "SELECT booking_id, coalesce(lot_id, -1), amount, basis FROM stock_booking_lots ORDER BY 1, 2, 3, 4" > "$OUT/stock_booking_lots-$db.txt"
done
log "exact: stock_booking_lots, every column but its identity id, numbers unrounded: $(cmp -s "$OUT/stock_booking_lots-adr0060_unedited.txt" "$OUT/stock_booking_lots-adr0060_edited.txt" && echo identical || echo DIFFERS), $(wc -l < "$OUT/stock_booking_lots-adr0060_edited.txt") rows"

# Where the averages differ in their last bits, the cause is read off the catalog: each
# database's view now, against its cache, and a copy of the unedited database whose caches are
# refilled again with migration 0316's statements, against the edited database exactly.
view_vs_cache() {
	q "$1" "SELECT count(*) FROM products_average_price v FULL JOIN cache__products_average_price c USING (product_id) WHERE v.price IS DISTINCT FROM c.price"
}
log "exact: average prices that differ from the database's own products_average_price now: unedited $(view_vs_cache adr0060_unedited), edited $(view_vs_cache adr0060_edited)"
dropdb --if-exists adr0060_refilled
createdb -T adr0060_unedited adr0060_refilled
q adr0060_refilled "BEGIN;
	DELETE FROM cache__products_average_price;
	INSERT INTO cache__products_average_price (product_id, price) SELECT product_id, price FROM products_average_price;
	DELETE FROM cache__products_last_purchased;
	INSERT INTO cache__products_last_purchased (product_id, amount, best_before_date, purchased_date, price, location_id, shopping_location_id)
	SELECT product_id, amount, best_before_date, purchased_date, price, location_id, shopping_location_id FROM products_last_purchased;
	COMMIT;" > /dev/null
q adr0060_refilled "SELECT product_id, price FROM cache__products_average_price ORDER BY product_id" > "$OUT/cache__products_average_price-adr0060_refilled.txt"
log "exact: a copy of the unedited database with 0316's refill run again: its average prices against the edited database's: $(cmp -s "$OUT/cache__products_average_price-adr0060_refilled.txt" "$OUT/cache__products_average_price-adr0060_edited.txt" && echo identical || echo DIFFER)"
dropdb adr0060_refilled

# Negative control: one cache price moved by 0.0001 must be reported, then it is put back.
log "negative control: moving one cache__products_average_price price by 0.0001 in adr0060_edited"
original=$(q adr0060_edited "SELECT price FROM cache__products_average_price WHERE product_id = (SELECT min(product_id) FROM cache__products_average_price)")
q adr0060_edited "UPDATE cache__products_average_price SET price = price + 0.0001 WHERE product_id = (SELECT min(product_id) FROM cache__products_average_price)" > /dev/null
compare_tables adr0060_unedited adr0060_edited > /dev/null
control=$differ
q adr0060_edited "UPDATE cache__products_average_price SET price = $original WHERE product_id = (SELECT min(product_id) FROM cache__products_average_price)" > /dev/null
log "negative control: $control table(s) reported as differing (expected 1)"
[ "$control" -eq 1 ] || status=1
log "elapsed: unedited $(cat "$OUT/elapsed-unedited.txt") s, edited $(cat "$OUT/elapsed-edited.txt") s"
log "0292 comparison $([ $status -eq 0 ] && echo PASSED || echo FAILED)"
exit $status
