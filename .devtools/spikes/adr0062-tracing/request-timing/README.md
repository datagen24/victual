# Whole-request timing for the ADR-0062 prologue

Times whole HTTP requests with and without decision 2's untraced prologue from
[ADR-0062](../../../../docs/adr/0062-database-logic-is-traced-per-request-behind-an-operator-switch.md).
The [parent spike](../README.md) times the prologue inside one transaction; this directory
times it inside requests the application serves.

ADR-0062 was accepted on 2026-12-28, before these results existed. Its prerequisite 3
records that whole requests were not timed, and the maintainer recorded open question 3's
tradeoff on the per-transaction numbers. The results below are evidence for
[issue 1158](https://github.com/datagen24/victual/issues/1158), which times a stock
booking and an API read before and after its change. They do not amend the accepted record.

## How it runs

The [`requests` job](../../../../.github/workflows/spike-adr0062.yml) runs
[`run.sh`](run.sh) against `postgres:15` and `postgres:16` with PHP 8.4. The script needs a
checkout with Composer dependencies installed and a role that may create a database.

CI runs the current harness against [the original application revision](https://github.com/datagen24/victual/commit/48cd2970db8039e64cb91281d4a92ed71284471f)
recorded in both results files. Use that revision to reproduce the comparison locally.
The application on `master` already sends the prologue. Applying the patch to it would
measure a second call. The separate tracing job continues to use the current checkout.

1. It applies [`prologue.patch`](prologue.patch) to the checkout and reverts it on exit. The
   patch adds one line after `BEGIN` in `DatabaseService::InTransaction()`, a call to
   `SpikePrologue::Run()`. That class is in [`prepend.php`](prepend.php), loaded with
   `auto_prepend_file`. It is never committed under `services/`.
2. It migrates a new database, boots demo mode once to generate the demo data, and stops.
3. It starts two `php -S` instances from the same tree with opcache on, on one database.
   `VICTUAL_SPIKE_PROLOGUE=1` makes one of them send the prologue with bound parameters,
   as decision 2 specifies, once per transaction. The identifier is generated once per
   request.
4. Production mode: it inserts an API key for the lowest-id user holding `ADMIN`, stored as
   `ApiKeyService::CreateApiKey()` stores one. It clears that user's `must_change_password`
   flag, which the first migration sets and which makes the auth middleware refuse the
   user's keys with 403. It checks that `GET /api/stock` answers 401 without the key and
   200 with it on both instances, then runs [`bench.py`](bench.py) with the key on every
   request.
5. Demo mode, which skips authentication: `bench.py` again, with the `/stockoverview` page
   added.

`bench.py` runs each scenario 100 times per instance per round, for seven rounds. The two
instances alternate going first. A round's median latency per instance is one sample, and
the paired difference per round is reported as median, minimum and maximum. Each request
opens a new connection.

Both instances count, for every request, the transactions `InTransaction()` opened and the
prologues sent. The script prints the counts per route.

## Results, 2026-12-28

Run at `48cd297` in
[workflow run 52204801143](https://github.com/datagen24/victual/actions/runs/52204801143).
Both versions ran on an AMD EPYC 7763 runner with 4 CPUs, PHP 8.4.29. The output is in
[results-pg15.txt](results-pg15.txt) and [results-pg16.txt](results-pg16.txt).

Median latency without the prologue, then the median paired difference with it, in
milliseconds:

| Request | Mode | PostgreSQL 15.20 | PostgreSQL 16.16 |
|---|---|---|---|
| `GET /api/stock` | API key | 44.2, +0.10 | 44.9, −0.07 |
| `GET /api/objects/products` | API key | 43.2, −0.00 | 44.3, −0.20 |
| `GET /api/stock/products/{id}` | API key | 69.9, +0.12 | 72.8, −0.31 |
| Add then consume, two requests | API key | 201, +3.9 | 208, −0.7 |
| `GET /api/stock` | Demo | 39.6, −0.05 | 38.4, −0.01 |
| Add then consume, two requests | Demo | 248, +2.7 | 249, +1.7 |
| `GET /stockoverview` | Demo | 935, +0.5 | 930, +1.3 |

Run-to-run noise without the prologue, the largest distance of a round from the median, was
0.5 to 4.5 ms for the reads, 19 to 43 ms for the write pair and 5 to 8 ms for the page.
Every difference is inside its noise; the results files hold the minimum and maximum of
each.

Transactions per request were the same in both modes and on both versions. No read
opened a transaction through `InTransaction()` or sent a prologue, and neither did API-key
authentication. Each add and each
consume opened one transaction and sent one prologue.

## Limits

- `php -S` serves one request at a time; production runs php-fpm. The prologue's cost is a
  database round trip, which the server model does not change.
- These reads pay nothing because they run outside `InTransaction()`. A read that depends
  on the acting user's settings (issue 1183) opens a transaction, and so does each write
  unit. Each such transaction pays one round trip, about 0.1 ms on these runners.
- Sessions, OAuth and reverse-proxy authentication were not timed.
