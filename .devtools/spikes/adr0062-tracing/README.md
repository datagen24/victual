# Database tracing spike

Evidence for acceptance prerequisites 1 to 3 of
[ADR-0062](../../../docs/adr/0062-database-logic-is-traced-per-request-behind-an-operator-switch.md)
and [issue 1158](https://github.com/datagen24/victual/issues/1158). The spike runs the
transaction prologue of decision 2, the helpers of decision 3 and the plan-capture detection
of decision 5 against a real server, as the application's login role. Its tables, view and
triggers are stand-ins in a throwaway database, `adr0062_spike`. The helper functions are
copies of the ADR's definitions for the spike only; issue 1158's implementation owns the real
ones. Nothing here changes application code.

## Run

In CI, the [`tracing` job](../../../.github/workflows/spike-adr0062.yml) runs the spike
against `postgres:15` and `postgres:16` service containers. It runs on demand and on pull
requests that change this directory or the workflow, and uploads the output and the server
log as artifacts.

Against any server you can reach as a superuser and whose log you can read:

```sh
LOG_CMD='cat /var/log/postgresql/postgresql-16-main.log' SUPER_PASSWORD=… \
    .devtools/spikes/adr0062-tracing/run.sh
```

[`run.sh`](run.sh) lists its settings. It needs `psql` 16 or later, for `\bind`, and
`pgbench`. The superuser only provisions: it creates the database, runs
[`deploy/postgres/roles.sql`](../../../deploy/postgres/roles.sql), and for prerequisite 2
changes two settings and the parameter grants. Every case connects as `victual_app` over TCP.
The order is:

1. Create `adr0062_spike`, run `roles.sql` against it, and install [schema.sql](schema.sql) as
   `victual_migrate`.
2. Prerequisite 1, on the server as found.
3. Prerequisite 3, on the server as found, with tracing off.
4. As the superuser, `ALTER SYSTEM SET session_preload_libraries = 'auto_explain'` and
   `ALTER SYSTEM SET log_line_prefix = '%m [%p] app=%a '`, then `pg_reload_conf()`. Neither
   needs a restart: both take effect for new sessions.
5. Prerequisite 2, changing the `GRANT SET ON PARAMETER` grants between cases.

On exit it resets both settings, revokes the grants and drops the database. `KEEP=1` leaves
them. The two roles stay, because `roles.sql` creates them server-wide. A failed case stops
the script with a non-zero exit.

The prologue is [prologue-untraced.sql](prologue-untraced.sql) in an untraced transaction
and [prologue-traced.sql](prologue-traced.sql) in a traced one. The traced form takes the
identifier, the `application_name` value and whether plan capture is requested, and returns
whether plan capture is active. Its `CASE` calls `set_config()` on the `auto_explain`
parameters only when every required parameter for the server's version is in `pg_settings`
and `has_parameter_privilege()` allows `SET` on it. [logscan.py](logscan.py) reads the slice
of the server log a case wrote and checks one claim about it.

## Cases

| Case | Claim | Evidence in the output |
|---|---|---|
| 1.1 | The application connects as `victual_app`, not a superuser; `auto_explain` is not loaded; `victual_app` can read `log_min_messages` | `ok` lines |
| 1.2 | The untraced prologue sets `victual.request_id` and `application_name`; `victual_tracing()` is false; `victual_trace()` returns false; the log does not contain the identifier | `ok` lines, `0 occurrence(s)` |
| 1.3 | The traced prologue with plan capture requested returns `plan_capture=f` without an error; a booking writes `victual_trace` lines carrying the identifier, in trigger order, at depths 1 and 2 | the log lines |
| 1.4 | The values survive `ROLLBACK TO SAVEPOINT`, including after a failed statement, and are gone after `COMMIT`, after `ROLLBACK`, and after a prologue sent outside `BEGIN` | `ok` lines |
| 2.0 | With `session_preload_libraries` set, the `auto_explain` parameters are in `pg_settings` for `victual_app` | `ok` line |
| 2.1 | With every required grant, a traced booking logs nested plans tagged `app=victual/<identifier>`, one of them the view `spike_stock_totals` read inside the trigger | the plan lines |
| 2.2.1 to 2.2.3 | With one of the first three grants missing, the prologue returns `plan_capture=f`, the transaction commits, the log slice has no plan, and trace lines are still written. Control: an unguarded `set_config()` of that parameter fails with `permission denied` | `0 auto_explain plan(s)`, the error text |
| 2.2.4 | PostgreSQL 16 only: the same with only `auto_explain.log_parameter_max_length` missing | as above |
| 2.3 | Tracing on, plan capture not requested (`DB_TRACE=all` without the header): no plans | `0 auto_explain plan(s)` |
| 2.4 | Inside a wrapper that sets `auto_explain.log_min_duration` to `-1`, a session-key lookup leaves the key out of the log; the same lookup outside the wrapper puts the key in the log, in the plan's `Index Cond` | `0` and `1 occurrence(s)`, the line |

Case 2.4 binds the key as a parameter (`\bind`), as PDO's server-side prepared statements do.
The key appears in the log because the custom plan substitutes the bound value into its
condition. On PostgreSQL 16, `auto_explain.log_parameter_max_length = 0` removes the separate
parameter list and does not remove the substituted value.

## Prerequisite 3 method

[`run.sh`](run.sh) runs five `pgbench` scripts as `victual_app`, with tracing off:
`pgbench -n -M prepared -c 1 -j 1 -T 10`. `-M prepared` matches PDO's server-side prepared
statements. One client measures the latency of one transaction without contention. The five
scripts run in turn within each round, and seven rounds run, so each round gives one paired
sample per comparison. Between rounds the superuser truncates and vacuums the two tables.

| Script | Transaction |
|---|---|
| [bench-tx-plain.sql](bench-tx-plain.sql) | `BEGIN`, one `INSERT` that fires a row trigger without a trace point, `COMMIT` |
| [bench-tx-prologue.sql](bench-tx-prologue.sql) | The same with the untraced prologue after `BEGIN` |
| [bench-tx-tracepoint.sql](bench-tx-tracepoint.sql) | The same as the first, with a guarded trace point in the row trigger |
| [bench-rows-plain.sql](bench-rows-plain.sql) | One `INSERT` of 1000 rows, the trigger without a trace point, rolled back |
| [bench-rows-tracepoint.sql](bench-rows-tracepoint.sql) | The same with the guarded trace point |

[summarise.py](summarise.py) reports the median, minimum and maximum latency of each script
and of the paired per-round differences. The prologue's cost per transaction is
`tx-prologue − tx-plain`. A trace point's cost per trigger call is
`(rows-tracepoint − rows-plain) / 1000`; the single-row pair shows whether it is visible in a
whole transaction.

## Results

Recorded 2026-12-27 with the spike at `379e97c`, on a branch from `master` at `035616e`. The
evidence for each acceptance prerequisite, with the log lines and the numbers, is in
ADR-0062's acceptance prerequisites. The full output is in three files:

| File | Where it ran |
|---|---|
| [results-pg15.txt](results-pg15.txt) | [Workflow run 52187041416](https://github.com/datagen24/victual/actions/runs/52187041416), `postgres:15` (15.20, image `sha256:5d4ebd8c…`), runner with 4 CPUs, AMD EPYC 7763 |
| [results-pg16.txt](results-pg16.txt) | The same run, `postgres:16` (16.16, image `sha256:8c56a5f8…`), runner with 4 CPUs, Intel Xeon 6973P-C |
| [results-pg16-local.txt](results-pg16-local.txt) | A cloud development container: Ubuntu's PostgreSQL 16.16 package, 4 CPUs, Intel Xeon at 2.10 GHz. A second data point for prerequisite 3 |

Every case passed in all three. In brief:

- Prerequisites 1 and 2 hold as the ADR states them on both versions, for the cases above.
  Case 2.4 shows both the risk and the mitigation: the session key is in the log without
  the wrapper and absent with it.
- Each `victual_trace` line is followed by a `CONTEXT` entry and a `STATEMENT` entry with
  the client's statement text, under the default `log_error_verbosity` and
  `log_min_error_statement`.
- With tracing off, a guarded trace point costs 0.16 to 0.33 µs per trigger call, the
  median per runner, and is within noise in a one-row transaction. The prologue adds
  0.08 to 0.14 ms to a one-row transaction, the same as an extra `SELECT 1`. That is
  outside run-to-run noise.

## Limits

- The stand-ins are small. A real trigger does more work than one assignment, so the trace
  point's share of a real trigger is smaller than its share here.
- The prologue's cost is one extra round trip: 0.05 to 0.12 ms here, over TCP on one host.
  Across a network it grows with the network's round-trip time.
- Issue 1158's bar, `run-tests.sh all` timing unchanged within noise, is measured on the
  implementation. This spike measures the two components that implementation adds.
- The spike reads the log through the server's standard error (`docker logs`) or the
  packaged log file. It does not exercise `jsonlog` or `logging_collector`.
