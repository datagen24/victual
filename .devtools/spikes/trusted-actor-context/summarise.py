#!/usr/bin/env python3
"""Summarise run.sh's read-path pgbench CSV, the way ADR-0062's spike summarises its own.

Rounds are interleaved, so each round's difference between two scenarios is one paired
sample. The median of those differences is the estimate; min and max are the spread.
"""
import csv
import statistics
import sys
from collections import defaultdict

SCENARIOS = ("read-plain", "read-roundtrip", "read-prologue", "read-joint", "read-separate", "read-policy")


def spread(xs):
    return f"median {statistics.median(xs):.4f}, min {min(xs):.4f}, max {max(xs):.4f}"


def main(path):
    lat = defaultdict(dict)
    with open(path, newline="") as f:
        for r in csv.DictReader(f):
            lat[r["scenario"]][int(r["round"])] = float(r["latency_ms"])
    rounds = sorted(lat["read-plain"])
    print(f"rounds: {len(rounds)}")
    print("latency per transaction, ms:")
    for s in SCENARIOS:
        print(f"  {s:15} {spread([lat[s][r] for r in rounds])}")

    def paired(a, b):
        return [lat[b][r] - lat[a][r] for r in rounds]

    def pct(a, b):
        return [(lat[b][r] / lat[a][r] - 1) * 100 for r in rounds]

    noise = [abs(lat["read-plain"][r] - statistics.median(lat["read-plain"].values())) for r in rounds]
    rows = [
        ("ADR-0062 prologue on the read path (read-prologue - read-plain)", "read-plain", "read-prologue"),
        ("an extra SELECT 1 instead (read-roundtrip - read-plain)", "read-plain", "read-roundtrip"),
        ("establishing a principal inside that prologue (read-joint - read-prologue)", "read-prologue", "read-joint"),
        ("joint prologue, total (read-joint - read-plain)", "read-plain", "read-joint"),
        ("establishing as its own statement instead (read-separate - read-joint)", "read-joint", "read-separate"),
        ("one holds() in the read (read-policy - read-joint)", "read-joint", "read-policy"),
        ("joint prologue and holds(), total (read-policy - read-plain)", "read-plain", "read-policy"),
    ]
    for label, a, b in rows:
        print(f"{label}:")
        print(f"  ms {spread(paired(a, b))}")
        print(f"  %  {spread(pct(a, b))}")
    print(f"run-to-run noise of read-plain, |round - median| ms: max {max(noise):.4f}")


if __name__ == "__main__":
    main(sys.argv[1])
