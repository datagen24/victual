#!/usr/bin/env python3
"""Time whole HTTP requests against two Victual instances that differ only in the prologue.

  bench.py OFF_URL ON_URL [--rounds 7] [--requests 100]

Each round runs every scenario on both instances, OFF first in odd rounds and ON first in
even ones, and records the median latency of the scenario's requests. A round's ON minus
OFF is one paired sample; the summary gives the median, minimum and maximum of those.

A request opens a new TCP connection, as a client without keep-alive does; php -S closes
the connection after each response in any case. The write scenario is a pair: add one
unit of a product, then consume it, so stock does not drift between rounds.
"""
import argparse
import http.client
import json
import statistics
import sys
import time
from urllib.parse import urlparse


EXTRA_HEADERS = {}


def request(base, method, path, body=None):
    u = urlparse(base)
    conn = http.client.HTTPConnection(u.hostname, u.port, timeout=60)
    headers = {"Accept": "application/json", **EXTRA_HEADERS}
    data = None
    if body is not None:
        data = json.dumps(body)
        headers["Content-Type"] = "application/json"
    t0 = time.perf_counter()
    conn.request(method, path, body=data, headers=headers)
    resp = conn.getresponse()
    payload = resp.read()
    elapsed = time.perf_counter() - t0
    conn.close()
    if resp.status >= 400:
        raise SystemExit(f"{method} {base}{path} -> {resp.status}: {payload[:300]!r}")
    return elapsed * 1000, payload


def pick_product(base):
    _, payload = request(base, "GET", "/api/stock")
    rows = json.loads(payload)
    for r in rows:
        if float(r.get("amount", 0)) >= 1:
            return int(r["product_id"])
    raise SystemExit("no product in stock to book against")


def scenarios(product, page=True):
    sc = {
        "GET /api/stock": [("GET", "/api/stock", None)],
        "GET /api/objects/products": [("GET", "/api/objects/products", None)],
        f"GET /api/stock/products/{product}": [("GET", f"/api/stock/products/{product}", None)],
        "add + consume (2 requests)": [
            ("POST", f"/api/stock/products/{product}/add", {"amount": 1}),
            ("POST", f"/api/stock/products/{product}/consume", {"amount": 1}),
        ],
    }
    if page:
        sc["GET /stockoverview (page)"] = [("GET", "/stockoverview", None)]
    return sc


def run(base, steps, n):
    times = []
    for _ in range(n):
        total = 0.0
        for method, path, body in steps:
            ms, _ = request(base, method, path, body)
            total += ms
        times.append(total)
    return statistics.median(times)


def spread(xs, fmt="{:.3f}"):
    return f"median {fmt.format(statistics.median(xs))}, min {fmt.format(min(xs))}, max {fmt.format(max(xs))}"


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("off")
    ap.add_argument("on")
    ap.add_argument("--rounds", type=int, default=7)
    ap.add_argument("--requests", type=int, default=100)
    ap.add_argument("--header", action="append", default=[], help="Name: value, sent on every request")
    ap.add_argument("--no-page", action="store_true", help="leave out the HTML page scenario")
    a = ap.parse_args()
    for h in a.header:
        name, value = h.split(":", 1)
        EXTRA_HEADERS[name.strip()] = value.strip()
    product = pick_product(a.off)
    sc = scenarios(product, page=not a.no_page)
    for steps in sc.values():  # warm opcache and caches on both instances
        run(a.off, steps, 5)
        run(a.on, steps, 5)
    res = {name: {"off": [], "on": []} for name in sc}
    for rnd in range(1, a.rounds + 1):
        order = ("off", "on") if rnd % 2 else ("on", "off")
        for name, steps in sc.items():
            for which in order:
                res[name][which].append(run(getattr(a, which), steps, a.requests))
        print(f"round {rnd} done", flush=True)
    print(f"rounds: {a.rounds}, requests per scenario per instance per round: {a.requests}")
    print("per-request latency, ms (median of each round's median; paired ON - OFF per round):")
    for name, r in res.items():
        diff = [b - x for x, b in zip(r["off"], r["on"])]
        rel = [(b / x - 1) * 100 for x, b in zip(r["off"], r["on"])]
        off_med = statistics.median(r["off"])
        noise = max(abs(x - off_med) for x in r["off"])
        print(f"  {name}")
        print(f"    off  {spread(r['off'])}")
        print(f"    on   {spread(r['on'])}")
        print(f"    diff {spread(diff)}")
        print(f"    %    {spread(rel, '{:.2f}')}")
        print(f"    noise of off, largest distance of a round from its median: {noise:.3f}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
