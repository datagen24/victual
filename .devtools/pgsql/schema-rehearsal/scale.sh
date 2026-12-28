#!/usr/bin/env bash
#
# Times the upgrade from v0.2.0-MVP on a ledger the size of a household's (ADR-0060 acceptance
# prerequisite 3), in one transaction and in forced batches, and requires both to end the same.
#
#   scale.sh <v0.2.0-MVP tree> <out dir> [products] [days]
#
# Run rehearse.sh first: its database at migration 288 is the start. The old release's own
# services book the ledger, which at the default 80 products over 1,000 days takes minutes, so CI
# does not run this. A grown database is kept as rehearsal1157_scale and used again.

set -euo pipefail

SOURCE=$(cd "${1:?v0.2.0-MVP tree}" && pwd)
OUT=$(mkdir -p "${2:?out dir}" && cd "$2" && pwd)
PRODUCTS=${3:-80}
DAYS=${4:-1000}
. "$(dirname "$0")/lib.sh"
status=0
record_environment

SCALE=rehearsal1157_scale
if [ "$(q postgres "SELECT count(*) FROM pg_database WHERE datname = '$SCALE'")" = 0 ]; then
	# Under another name until it is complete, so that a half-grown one is never used.
	copy_of rehearsal1157_source rehearsal1157_growing
	schema_dump rehearsal1157_growing "$OUT/schema-before-growing.sql"
	# v0.2.0-MVP's stock_edited_entries is quadratic in the ledger and is read by most bookings, so
	# growing a large one under it does not finish. Migration 0302's definition returns the same rows
	# (pgTAP 028). It stands in while the ledger grows, and the old one is back before the upgrade.
	original=$(q rehearsal1157_growing "SELECT pg_get_viewdef('stock_edited_entries'::regclass)")
	sed -n '/^CREATE OR REPLACE VIEW stock_edited_entries AS/,/;$/p' "$TARGET/migrations/0302.pgsql.sql" | psql -X -q -v ON_ERROR_STOP=1 -d rehearsal1157_growing
	start=$(now)
	php_at "$SOURCE" rehearsal1157_growing "$TARGET/.devtools/pgsql/ledger-generator.php" --app="$SOURCE" --products="$PRODUCTS" --days="$DAYS" > "$OUT/grow.txt"
	q rehearsal1157_growing "CREATE OR REPLACE VIEW stock_edited_entries AS $original" > /dev/null
	schema_dump rehearsal1157_growing "$OUT/schema-after-growing.sql"
	cmp "$OUT/schema-before-growing.sql" "$OUT/schema-after-growing.sql" || { log 'the old schema was not put back'; exit 1; }
	log "grown in $(since "$start") s: $(tail -1 "$OUT/grow.txt")"
	q postgres "ALTER DATABASE rehearsal1157_growing RENAME TO $SCALE" > /dev/null
fi
log "source: migration $(q $SCALE 'SELECT max(migration) FROM migrations'), $(q $SCALE 'SELECT count(*) FROM stock_log') stock_log rows, $(q $SCALE 'SELECT count(*) FROM stock') stock rows, $(q $SCALE 'SELECT count(*) FROM products') products, $(q postgres "SELECT pg_size_pretty(pg_database_size('$SCALE'))")"

upgrade() { # <name> [argument]
	local name=$1 db=rehearsal1157_scale_$1
	shift
	copy_of $SCALE "$db"
	start=$(now)
	php_at "$TARGET" "$db" bin/victual-migrate "$@" > "$OUT/migrate-$name.txt" 2>&1 || { cat "$OUT/migrate-$name.txt"; log "$name FAILED"; exit 1; }
	log "$name: $(since "$start") s; $(grep '^mode:' "$OUT/migrate-$name.txt"); $(grep '^locks held' "$OUT/migrate-$name.txt" || true)"
	start=$(now)
	php_at "$TARGET" "$db" bin/victual-migrate > "$OUT/again-$name.txt" 2>&1
	log "$name, run again with nothing to do: $(since "$start") s"
	schema_dump "$db" "$OUT/schema-$name.sql"
	snapshot "$db" "$OUT/data-$name.json"
}
upgrade whole
upgrade batched --batched

if cmp -s "$OUT/schema-whole.sql" "$OUT/schema-batched.sql"; then log 'schema, owners and privileges are identical'; else log 'the schemas DIFFER'; status=1; fi
if python3 "$HERE/compare_data.py" "$OUT/data-whole.json" "$OUT/data-batched.json" > "$OUT/data.txt"; then log "$(tail -1 "$OUT/data.txt")"; else tail -20 "$OUT/data.txt"; status=1; fi

log "scale rehearsal $([ $status -eq 0 ] && echo PASSED || echo FAILED)"
exit $status
