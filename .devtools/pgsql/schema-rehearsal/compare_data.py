"""Compares two snapshots of upgrade-rehearsal/snapshot.php, table by table.

    compare_data.py <a.json> <b.json>

Two runs of one release differ in the moment each ran, and in the generated ids of the three caches,
which a reconciler empties and refills once per run that changes them. So do the generated ids of the
two lineage tables: stock_lineage_backfill() inserts the rows of a join, whose order follows the plan
the server picked. No table refers to any of those ids, and the rest of each row is compared.
The columns below hold one or the other and are left out, by name. Nothing else is.
"""
import json
import sys

LEFT_OUT = {
    "migrations": {"execution_time_timestamp"},
    "schema_objects": {"applied_at"},
    "schema_image": {"recorded_at"},
    "system_db_changed_time": {"changed_time"},
    "roles": {"row_created_timestamp"},
    "cache__products_average_price": {"id"},
    "cache__products_last_purchased": {"id"},
    "cache__quantity_unit_conversions_resolved": {"id"},
    "stock_row_lots": {"id"},
    "stock_booking_lots": {"id"},
}


def rows(snapshot, table):
    skip = LEFT_OUT.get(table, set())
    kept = [{k: v for k, v in row.items() if k not in skip} for row in snapshot["tables"][table]["rows"].values()]
    return sorted(json.dumps(row, sort_keys=True) for row in kept)


a, b = (json.load(open(path)) for path in sys.argv[1:3])
assert a["tables"], "the snapshot has no tables"
failed = set(a["tables"]) ^ set(b["tables"])
total = 0
for table in sorted(set(a["tables"]) & set(b["tables"])):
    left, right = rows(a, table), rows(b, table)
    total += len(left)
    if left != right:
        failed.add(table)
        print(f"DIFFERS {table}: {len(left)} and {len(right)} rows")
        for row in sorted(set(left) - set(right))[:3]:
            print("  first only: ", row[:400])
        for row in sorted(set(right) - set(left))[:3]:
            print("  second only:", row[:400])
left_out = ", ".join(f"{t}.{c}" for t in sorted(LEFT_OUT) for c in sorted(LEFT_OUT[t]))
print(f"{'FAILED' if failed else 'ok'}: data of {len(a['tables'])} tables, {total} rows, {len(failed)} differ; left out: {left_out}")
sys.exit(1 if failed else 0)
