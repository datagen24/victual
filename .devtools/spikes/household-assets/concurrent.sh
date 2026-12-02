#!/usr/bin/env bash
# Two sessions install the same battery at once through direct writes. The partial unique
# index must let exactly one commit.
set -euo pipefail
psql -X -q -v ON_ERROR_STOP=1 -c "INSERT INTO batteries (id, name, form_factor, chemistry) VALUES (9, 'Race pack', '18V pack', 'li-ion')"
psql -X -q -c "BEGIN; INSERT INTO battery_installations (battery_id, asset_id) VALUES (9, 1001); SELECT pg_sleep(2); COMMIT;" >/dev/null 2>&1 &
a=$!
sleep 0.5
set +e
b_out=$(psql -X -q -c "INSERT INTO battery_installations (battery_id, asset_id) VALUES (9, 1002)" 2>&1)
b=$?
set -e
wait $a
active=$(psql -X -tA -c "SELECT count(*) FROM battery_installations WHERE battery_id = 9 AND removed_at IS NULL")
if [ "$b" -ne 0 ] && grep -q 'battery_installations_one_active' <<<"$b_out" && [ "$active" = 1 ]; then
	echo "PASS P17 two concurrent installations of one battery: one commits, the other waits and is refused"
else
	echo "FAIL P17: session B exit $b, active $active: $b_out"; exit 1
fi
