#!/usr/bin/env python3
"""Summarise run.sh's pgbench CSV: per-scenario latency, and the paired per-round costs.

Rounds are interleaved, so each round's difference between two scenarios is one paired
sample. The median of those differences is the estimate; min and max are the spread.
"""
import csv
import statistics
import sys
from collections import defaultdict

ROWS = 1000  # rows per statement in the rows-* scenarios


def spread(xs):
    return f"median {statistics.median(xs):.4f}, min {min(xs):.4f}, max {max(xs):.4f}"


def main(path):
    lat = defaultdict(dict)
    for r in csv.DictReader(open(path)):
        lat[r["scenario"]][int(r["round"])] = float(r["latency_ms"])
    rounds = sorted(lat["tx-plain"])
    print(f"rounds: {len(rounds)}")
    print("latency per transaction, ms:")
    for s in ("tx-plain", "tx-roundtrip", "tx-prologue", "tx-tracepoint", "rows-plain", "rows-tracepoint"):
        xs = [lat[s][r] for r in rounds]
        print(f"  {s:16} {spread(xs)}")

    def paired(a, b, scale=1.0):
        return [(lat[b][r] - lat[a][r]) / scale for r in rounds]

    pro = paired("tx-plain", "tx-prologue")
    rel = [(lat["tx-prologue"][r] / lat["tx-plain"][r] - 1) * 100 for r in rounds]
    noise = [abs(lat["tx-plain"][r] - statistics.median(lat["tx-plain"].values())) for r in rounds]
    print("prologue, per transaction (tx-prologue - tx-plain):")
    print(f"  ms {spread(pro)}")
    print(f"  %  {spread(rel)}")
    print(f"  run-to-run noise of tx-plain, |round - median| ms: max {max(noise):.4f}")
    rt = paired("tx-plain", "tx-roundtrip")
    work = paired("tx-roundtrip", "tx-prologue")
    print("of which one extra round trip (tx-roundtrip - tx-plain, a SELECT 1):")
    print(f"  ms {spread(rt)}")
    print("and the two set_config() calls beyond it (tx-prologue - tx-roundtrip):")
    print(f"  ms {spread(work)}")
    tp1 = paired("tx-plain", "tx-tracepoint")
    print("guarded trace point, one trigger call per transaction (tx-tracepoint - tx-plain):")
    print(f"  ms {spread(tp1)}")
    tpn = paired("rows-plain", "rows-tracepoint", ROWS)
    reln = [(lat["rows-tracepoint"][r] / lat["rows-plain"][r] - 1) * 100 for r in rounds]
    print(f"guarded trace point, per trigger call ({ROWS} calls per statement):")
    print(f"  us {spread([x * 1000 for x in tpn])}")
    print(f"  %  {spread(reln)} of a statement whose row trigger does one assignment")


if __name__ == "__main__":
    main(sys.argv[1])
