# ADR-0062: Database logic is traced per request behind an operator switch, and plan capture and statement statistics are optional

- **Status:** **Proposed.** Nothing here constrains work until the maintainer accepts it in a
  separate pull request. Issue 1158 is not implemented before that acceptance. Amended
  2026-12-27: decision 2 defines the transaction prologue shared with ADR-0063 and records
  issue 1183's outcome, and decision 3 uses `pg_current_xact_id_if_assigned()`. Amended
  2026-12-28 with the spike's results: the prologue's measured tradeoff (question 3), the
  log entries every trace line brings (decision 3), the wrappers' second duty (decision 5),
  an operator note (decision 7) and a release rule for the credential cases (prerequisite 2).
  Acceptance prerequisites 1 to 4 are met.
- **Decider:** datagen24 (maintainer). Acceptance is its own pull request; see the
  lifecycle rule in [the index](README.md).
- **Recorded:** 2026-12-01, against `master` at `d997942`. Design only: it changes no code,
  reserves no migration number and amends no accepted record.
- **Referenced by:** [issue 1158](https://github.com/datagen24/victual/issues/1158).
- **Builds on:** accepted
  [ADR-0059](0059-domain-logic-lives-in-postgresql-and-the-application-host-is-a-thin-layer.md),
  whose decision 7 makes issue 1158 a prerequisite of every write unit and of the error
  registry (issue 1181). Applies its decision 5 (optional extensions, no server-level
  configuration), decision 8 (transaction-scoped settings) and decision 3c requirement 1 (a
  custom setting is never trusted for authorization). Extends the error logging of
  [plan 11](../plans/11-api-error-handling.md). Keeps accepted
  [ADR-0005](0005-wire-contract-is-the-invariant.md) unchanged: no JSON body changes.
  Treats trace output as a leak path under accepted
  [ADR-0006](0006-authenticated-issues-in-scope.md).

## Context

ADR-0059 moves domain rules into PostgreSQL. A single API write then runs a chain of
triggers, trigger functions and views. When the result is wrong, nothing records which
objects ran, in what order, with which inputs, or how long each took. ADR-0003's seed
incident is an example: an empty table made `quantity_unit_conversions_resolved` return
nothing, and the failure surfaced two layers away as a `recipes_pos` refusal.

No record owns observability. Plan 11 added the error log; this record adds request
correlation and database tracing alongside it.

### State of the tree

Checked 2026-12-01 against `d997942`:

- **No request identifier exists.** Nothing in `middleware/`, `services/` or `controllers/`
  reads or emits `X-Request-Id`. The name `correlation_id` is already taken by a domain
  column: `stock_log.correlation_id` groups the bookings of one stock edit or transfer
  (`services/StockService.php:1093`). The request identifier in this record is a
  different thing and does not reuse that name.
- **Error logging.** `ExceptionController::LogException()` writes one line per uncaught
  exception through `helpers/StderrLogger.php` to `php://stderr`, with method, path,
  status and exception class. Plan 11 forbids the request body in that line. Successful
  requests are not logged.
- **Middleware order.** `app.php` registers, from the outside in: `CorsMiddleware`,
  `JsonMiddleware`, Slim's error middleware with `ExceptionController`,
  `SchemaVersionMiddleware`, routing, the authentication middleware, `LocaleMiddleware`
  (`middleware/README.md`).
- **One connection per request.** `DatabaseService::GetDbConnectionRaw()` opens one PDO
  connection per PHP process on first use. `PDO::ATTR_PERSISTENT` is not set.
  `PostgresDialect::OnConnected()` runs `SET TIME ZONE` and `SET DateStyle` for the
  session, and `PostgresDialect::SetCurrentUserId()` sets `victual.user_id` with
  `set_config(..., false)` (`services/Database/PostgresDialect.php:699`). Both are
  session-scoped; issue 1183 owns that fix.
- **Transactions.** `DatabaseService::InTransaction()` is the only place the application
  opens a transaction (`services/DatabaseService.php:301`). An inner call joins the outer
  one. It uses no savepoints. Not every write goes through it: for example
  `GenericEntityApiController` deletes a row with `$row->delete()` outside any explicit
  transaction (`controllers/Api/GenericEntityApiController.php:351`), so that statement
  autocommits.
- **No trace points.** One `RAISE` below `WARNING` exists across `migrations/` and
  `db/pgsql/`: a `RAISE NOTICE` in migration 0320. No `auto_explain` or
  `pg_stat_statements` configuration exists in `deploy/` or `nix/`.
- **PostgreSQL is operator-provided** and outside the chart (ADR-0010;
  `deploy/helm/victual/values.yaml`). The minimum server version is 15
  (`PostgresDialect::MINIMUM_MAJOR_VERSION`).

### PostgreSQL behaviour this record relies on

From the PostgreSQL 15 documentation, which is the minimum version:

- `set_config(name, value, true)` and `SET LOCAL` last until the end of the current
  transaction. Outside a transaction block, `SET LOCAL` has no effect and raises a
  warning. A value set inside a savepoint reverts when that savepoint is rolled back.
- Custom settings such as `victual.request_id` can be set by any role.
  `application_name` can be set by any role, is truncated to 63 bytes, and characters
  outside printable ASCII are replaced with `?`.
- `RAISE LOG` writes to the server log when `log_min_messages` is `log` or less severe.
  The default is `warning`, and in that ordering `LOG` ranks above `WARNING`, so `LOG` is
  written by default. The same message reaches the client only when
  `client_min_messages` is `log` or lower. The default is `notice`, and in that ordering
  `LOG` ranks below `NOTICE`, so it is not sent by default. Log output is written when the
  statement runs, so it survives a rollback.
- `auto_explain` parameters are superuser-only (`PGC_SUSET`). A non-superuser can change
  them only after a superuser runs `GRANT SET ON PARAMETER`, which PostgreSQL 15 added.
  The library must be loaded by `shared_preload_libraries` or
  `session_preload_libraries`, or by `LOAD`, which a non-superuser can run only for a
  library in `$libdir/plugins`. Its parameters appear in `pg_settings` only once the
  library is loaded. `has_parameter_privilege()` answers whether the current role may set
  a parameter.
- `pg_stat_statements` requires `shared_preload_libraries` and a server restart. Its
  extension is not trusted, so `CREATE EXTENSION` needs a role the operator chooses.
  Reading other roles' query text needs `pg_read_all_stats`. Nested statements inside
  functions and triggers are counted only with `pg_stat_statements.track = all`, which is
  superuser-only.

## Decision

### Decision 1: Every request has one request identifier, which the host generates

- **Generation.** The host generates the identifier at the start of every HTTP request: 16
  bytes from `random_bytes()`, written as 32 lowercase hexadecimal characters. A `bin/`
  command generates one per run in the same form.
- **Incoming `X-Request-Id`.** An incoming header is untrusted input. It is accepted only
  if it matches `^[A-Za-z0-9._:-]{1,64}$`; anything else is discarded without being logged.
  An accepted value is never used as the request identifier. It is recorded beside it as
  `upstream_request_id` in the host's log lines, so an ingress controller's or reverse
  proxy's own identifier can be followed into Victual's logs. The reason is that a client
  chooses the header: if it became the identifier, any caller could make its request
  indistinguishable from another one in the logs.
- **Response header.** Every response, API and page, success and error, carries
  `X-Request-Id` with the host's identifier. No JSON body changes: under ADR-0005, adding
  the identifier to plan 11's error body is a separate decision (open question 2).
- **Middleware.** A request-identifier middleware is registered outermost, outside
  `CorsMiddleware`. It therefore runs before every other layer, sees every response
  including a CORS preflight and an error rendered by `ExceptionController`, and the
  identifier exists before any database work. `CorsMiddleware` adds `X-Request-Id` to
  `Access-Control-Expose-Headers` so a browser client can read it.
- **Request scope.** The identifier is request-scoped state. It is not carried into the next
  request served by the same process, and a worker-mode runtime resets it at request
  start (ADR-0007).
- **Not domain data.** The identifier is diagnostic. It is never written into a domain
  table, never used for authorization, idempotency or audit, and is unrelated to
  `stock_log.correlation_id`.

### Decision 2: The identifier reaches PostgreSQL inside every transaction the host opens

- **The transaction prologue.** Immediately after `BEGIN` in the outermost call of
  `DatabaseService::InTransaction()`, before any other statement and before `$work()`, the
  host sends one statement with bound parameters: the transaction prologue. Nothing runs
  between `BEGIN` and the prologue. Under this record the prologue is:

  ```sql
  SELECT set_config('victual.request_id', $1, true),
         set_config('application_name', $2, true)
  ```

  `$1` is the identifier. `$2` is `victual/` followed by the identifier, 40 characters,
  inside the 63-byte limit. When tracing applies to the request (decision 4), the same
  statement also sets `victual.trace` to `on`, so tracing costs no extra round trip.
  `SET LOCAL` is not used, because it takes no bind parameters.
- **One prologue for every per-transaction setting.**
  [ADR-0063](0063-a-transactions-principal-is-established-once-through-gated-database-entry-points.md)
  requires its principal entry point to run immediately after `BEGIN`, before any other
  statement. That call joins this prologue, in the same `SELECT`. The request identifier does
  not affect the principal, so their order inside the statement does not matter. Until issue
  1179 lands, the prologue holds only this record's settings. A later per-transaction setting
  joins the prologue too, and does not add a statement before it.
- **Scope.** The values are transaction-local, as ADR-0059 decision 8 requires. They are
  set before any savepoint, so a rolled-back savepoint cannot remove them, and they cannot
  leak to another client under a transaction-mode pooler.
- **Statements outside `InTransaction()`.** An autocommitted statement carries no
  identifier and is never traced. Before the first write unit that relies on a trace, the
  implementation of issue 1158 moves every API write onto `InTransaction()`, starting with
  `GenericEntityApiController`'s delete. Issue 1183 (PR 1195) settled how reads establish
  their context. A read that depends on the acting user runs in its own transaction through
  `InTransaction()` (`DatabaseService::WithActingUserContext()`), so it carries the
  identifier. Every other autocommitted read stays untagged and untraced. To trace one, the
  read is brought under `InTransaction()`.
- **Other connections.** Infrastructure connections under ADR-0059 decision 8 (the
  migration lock, the publication lock) set the same values inside each transaction they
  open.

### Decision 3: PL/pgSQL trace points call one helper, and do nothing when tracing is off

- **Functions.** Two functions are added through issue 1157's source-file model:
  - `victual_tracing() RETURNS boolean`, `LANGUAGE sql STABLE`, returning
    `coalesce(current_setting('victual.trace', true), '') = 'on'`. Any other value,
    including an unset setting, an empty string, `true` and `ON`, means off.
  - `victual_trace(object text, event text, detail jsonb) RETURNS boolean`,
    `LANGUAGE plpgsql`, `SECURITY INVOKER`. When `victual_tracing()` is false it returns
    false and does nothing else. Otherwise it runs one `RAISE LOG` and returns true. The
    return value exists so a pgTAP test can assert the no-op.
- **Trace point form.** A trace point is guarded, so a disabled trace point does not build
  its arguments:

  ```sql
  IF victual_tracing() THEN
      PERFORM victual_trace(TG_NAME, 'enter',
          jsonb_build_object('op', TG_OP, 'table', TG_TABLE_NAME, 'id', NEW.id));
  END IF;
  ```

  With tracing off, the cost of one trace point is one call to `victual_tracing()`, which
  reads one setting.
- **Log line.** The line is `victual_trace ` followed by one JSON object:
  - `request_id`: `current_setting('victual.request_id', true)`, or null.
  - `object`: the trigger, function or view name passed by the caller.
  - `event`: `enter`, `exit` or `note`.
  - `depth`: `pg_trigger_depth()`.
  - `txid`: `pg_current_xact_id_if_assigned()`. The `txid_*` functions it replaces have been
    deprecated since PostgreSQL 13.
  - `clock`: `clock_timestamp()`, so durations come from successive lines.
  - `detail`: the caller's JSON object.

  JSON escapes control characters, so a value cannot start a new log line.
- **Entries that come with each line.** Under the server defaults, PostgreSQL writes two more
  entries after each trace line: a `CONTEXT` entry naming the PL/pgSQL function and line, and
  a `STATEMENT` entry holding the client's statement text. `log_min_error_statement`
  defaults to `error`, and `LOG` ranks above `ERROR` there. The query builder, the LessQL
  fork, writes values into the SQL text instead of binding them: `where()` produces
  `column = 'value'` and `update()` produces `SET column = 'value'`. A `STATEMENT` entry
  can therefore hold values from the statement, credentials included, that a trace point
  itself may never carry. Decision 5's wrappers keep tracing off inside credential code
  for this reason.
- **Placement.** Every trigger function touched by an ADR-0059 unit gets an `enter` trace
  point carrying `TG_NAME`, `TG_OP`, `TG_TABLE_NAME` and the row's key columns. A domain
  operation function gets `enter` and `exit` trace points. A view cannot hold a trace
  point; its plan is covered by decision 5. Adding trace points to existing triggers that
  no unit touches is not required by this record.
- **What a trace point never carries.** Password hashes, API-key hashes, session tokens,
  OAuth secrets, file contents and label artifact bytes. Review enforces this. A trace
  point on `users`, `api_keys`, `sessions` or another credential table carries key
  columns only.

### Decision 4: Tracing is off by default, and only the operator or an administrator turns it on

- **Setting.** A new setting, `DB_TRACE` (environment variable `VICTUAL_DB_TRACE`), takes
  three values:
  - `off`, the default: nothing is traced.
  - `request`: a request is traced only when it sends the request header below and its
    caller qualifies.
  - `all`: every request and every `bin/` command run is traced.

  Any other value fails configuration validation. `DB_TRACE` is not added to
  `SystemApiController::EXPOSED_SETTINGS`.
- **Request header.** In `request` mode, `X-Victual-Trace: on` turns tracing on for that
  request if the authenticated principal's effective permissions include `ADMIN`. For an
  API key that is the intersection of the owner's permissions and the key's subset
  (ADR-0044); a key whose subset omits `ADMIN` does not qualify even if its owner holds
  it. A service credential under ADR-0057 never qualifies: that record's decision on
  packages states that a package never contains `ADMIN`, so no service credential can
  turn tracing on for its own requests. An operator traces service-credential traffic
  with `DB_TRACE=all`. Letting a service credential request tracing would need an
  amendment to ADR-0057.
- **In `all` mode.** Every request is traced without the header. A qualifying header
  additionally turns on plan capture for that request (decision 5).
- **Refusal.** A request that sends the header without qualifying, or in `off` mode, is
  served exactly as if it had not sent the header: no different status and no different
  body, so the wire does not move. The host writes one warning line with the request
  identifier and the user id, so an attempt is visible in the log.
- **When it takes effect.** The header is evaluated after authentication, so in `request`
  mode the transactions that authentication itself opens are not traced. In `all` mode
  they are.
- **CORS.** `X-Victual-Trace` is not added to `Access-Control-Allow-Headers`, so a
  cross-origin browser page cannot send it.
- **Why a custom setting is acceptable here.** `victual.trace` and `victual.request_id`
  are custom settings, which any SQL session can set. ADR-0059 decision 3c requirement 1
  forbids trusting a custom setting for authorization. These settings grant nothing: they
  only add lines to the server log. A session that sets `victual.trace` itself, such as an
  operator in `psql` or a host bug, already has the database access whose data the trace
  would log. An operator who wants to trace a `psql` session runs
  `SET victual.trace = 'on'`.

### Decision 5: Plan capture uses `auto_explain` when the operator provides it

- **Only on an administrator's explicit request.** The application turns on plan capture
  only for a request that sent `X-Victual-Trace: on` and qualified under decision 4. That
  holds in `request` mode and in `all` mode. `DB_TRACE=all` on its own enables guarded
  trace points and correlation and never captures plans, and a `bin/` command run never
  captures plans.
- **Required parameters.** Plan capture sets these parameters with
  `set_config(..., true)`:
  - `auto_explain.log_min_duration` to `0`;
  - `auto_explain.log_nested_statements` to `on`;
  - `auto_explain.log_format` to `json`;
  - on PostgreSQL 16 and later, `auto_explain.log_parameter_max_length` to `0`.

  Three parameters are required on PostgreSQL 15 and four on PostgreSQL 16 and later,
  where the fourth exists. `log_analyze` is not set, because it adds timing overhead to
  every statement. The plans of views read inside functions and triggers are then logged
  for that transaction only.
- **Detection, per parameter and per transaction.** `GRANT SET ON PARAMETER` is granted
  one parameter at a time, so a check on one parameter does not prove the others. Plan
  capture is active only if every required parameter for the server's version is present
  in `pg_settings`, which means the library is loaded, and
  `has_parameter_privilege(current_user, <parameter>, 'SET')` is true for each. If any
  check fails, including only the fourth on PostgreSQL 16 or later, none of the
  parameters is set, so a partial grant never makes the transaction fail. The check is part of decision 2's statement
  in every traced transaction, as a `CASE` that calls `set_config()` only when every
  condition holds, and it returns whether plan capture is active. It is evaluated on the
  backend that runs that transaction. Under a transaction-mode pooler, consecutive
  transactions of one request can run on backends with different configuration, and each
  is judged on its own. No check runs when the request is not traced.
- **Absent.** If plan capture is not active in a traced transaction, the host traces it
  without plans and writes one line per request saying plan capture was unavailable. The
  host never runs `LOAD`, never calls `ALTER SYSTEM` and never requires superuser.
- **Credentials stay out of captured plans.** The exclusion list of decision 3 binds trace
  points, which Victual writes. It does not bind `auto_explain`, which logs the text and
  plan of every statement in the transaction. A custom plan substitutes bound values
  into its conditions. Since migration 0321 (issue #1209), `sessions.session_key` holds
  the SHA-256 of each session key (`SessionService::HashKey()`), so a captured plan of a
  session lookup puts that digest in the server log, not a usable key. The digest still
  identifies a live session row. Other credential code binds values that a plan would
  show: password hashes, and special-purpose calendar keys, which `api_keys` stores
  readable (migration 0264). Therefore:
  - Plan capture starts only in transactions opened after authentication has finished.
    Authentication's own transactions are never plan-captured.
  - Code that reads or writes credentials runs inside a host wrapper that sets
    `auto_explain.log_min_duration` to `-1` with `set_config(..., true)` for its duration
    and restores the previous value after it. This covers `SessionService`,
    `ApiKeyService`, password verification and change, and token validation.
  - The same wrapper also sets `victual.trace` to `off` with `set_config(..., true)` for its
    duration, and restores the previous value after it. No trace line, and so no
    `STATEMENT` entry (decision 3), is written inside credential code. This needs no
    privilege, because `victual.trace` is a custom setting. The wrapper does nothing when
    neither tracing nor plan capture is active. Restricting capture to administrators'
    requests does not make the wrappers optional: an administrator's traced request can
    change a password, revoke sessions or manage API keys.
  - Setting `auto_explain.log_parameter_max_length` to `0` stops `auto_explain` from
    logging bind parameter values as a separate list. It does not redact literals that a
    custom plan has already substituted into its conditions. The wrappers are the
    protection against those literals.
  - A pgTAP or PHPUnit test asserts that no session key, API key or password hash
    appears anywhere in the server log for requests made after authentication. It runs
    each case twice: once traced with plan capture, and once traced without it. The cases
    are: a password change, a revocation of other sessions, the creation and deletion of
    an API key, and a logout. The test stays in the suite, so a new credential path that
    skips the wrapper fails it.

  Captured plans can still contain other household data, as decision 7 states.
- **Server-wide thresholds.** An operator who configures `auto_explain` for the whole
  server, for example `log_min_duration = 500ms`, keeps that configuration. The host
  changes it only inside a traced transaction, and only when it was granted `SET`. The
  operator guide warns that such a configuration can log a session lookup slower than
  its threshold, with the session key's digest, independently of Victual's tracing.
- **Correlation.** `auto_explain` lines do not contain `victual.request_id`. They are
  correlated through `application_name`: the operator includes `%a` in `log_line_prefix`,
  or uses `log_destination = jsonlog`, which includes it. The operator guide documents
  both options.

### Decision 6: Statement statistics are an operator tool, and the application does not read them

`pg_stat_statements` aggregates by statement and cannot be correlated with one request.
Victual does not create the extension, read its view or expose it through any endpoint.
Query text in the view can contain literal values. The operator guide documents how to
install it (`shared_preload_libraries`, `CREATE EXTENSION`,
`pg_stat_statements.track = all` for nested statements) and which queries find slow
functions and triggers. The application's behaviour is the same whether it is present or
absent, as ADR-0059 decision 5 requires.

### Decision 7: Trace output goes only to the server log, and the manual says it holds household data

- **Sink.** Trace lines go to the PostgreSQL server log, and the host's lines go to
  `php://stderr` through `StderrLogger`. Neither appears in an API response, a page, the
  MQTT state, an InfluxDB event or the outbox.
- **No client delivery.** The host never sets `client_min_messages` to `log` or a lower
  level, and never installs a notice handler, such as PHP 8.4's
  `Pdo\Pgsql::setNoticeCallback()`, that forwards server messages into a response. A
  test asserts both.
- **Content.** Trace output is unredacted. It can include prices and other fields that
  plan 19's `FieldPolicy` hides from some users, and row data of every user. Decisions 3
  and 5 keep credentials out of it, but a trace log is still sensitive. The operator guide
  states that a trace log contains unredacted household data. It also
  states that on a shared or managed PostgreSQL server the trace lines land in that
  server's log, readable by whoever administers it. Tracing must not be turned on there
  unless that is acceptable.
- **Server settings that widen the log.** The operator guide names two.
  `log_parameter_max_length_on_error` must stay at its default, `0`, or bound values are
  logged with each trace line's `STATEMENT` entry. An operator may lower
  `log_min_error_statement` to drop the `STATEMENT` entries, at the cost of losing the
  statement text for real errors as well. That setting needs a superuser. The host never
  changes either one.
- **Log check.** When tracing is on for a request, the host reads `log_min_messages`. Any
  role can read it with `current_setting()`. If the setting would discard `LOG`, the host
  writes one warning line saying the trace lines will not be written.
- **Host log line.** When tracing is on for a request, the host writes one line at the
  end: request identifier, upstream identifier if any, method, path, status, user id and
  whether plan capture was active. Plan 11's rule holds: no request body and no query
  string values. Plan 11's error line gains `request_id` and, when present,
  `upstream_request_id`, whether or not tracing is on.

## Consequences

**Every failure has an identifier the operator can search for.** The response header,
plan 11's error line and the server's `application_name` carry the same value. ADR-0059
decision 2's "unexpected backstop activation is recorded through operational telemetry"
has a request to attach to.

**One extra statement per transaction.** Decision 2 adds one `SELECT set_config(...)` round
trip to every transaction the host opens, traced or not. Acceptance prerequisite 3
measures it. If it is not within noise, open question 3 decides between setting the
identifier only on traced requests and accepting the cost.

**Trace points are code.** Each write unit adds trace points to the triggers and functions
it touches, and reviews them against decision 3's exclusion list. A trigger function grows
by three lines per trace point.

**Trace volume is the operator's responsibility.** `all` mode on a busy household server
can write many lines per booking. `auto_explain` adds a plan per statement, but only on an
administrator's explicitly traced requests. `request` mode exists so a single failing call
can be traced without that volume.

**Shared servers limit what tracing can show.** Without `auto_explain` and the `SET` grant,
a trace shows the order, inputs and timing of trigger and function calls, and no plans.
That is decision 5's intended degradation.

**The trace is not a security log.** A custom setting carries the switch, so a session with
database access can turn tracing on for itself. That is acceptable because it reveals
nothing to that session, but trace lines are not evidence of who asked for them. Plan 11's
error log and the host's per-request line are.

## Options considered

- **Use an accepted `X-Request-Id` as the identifier.** Rejected for the reason in
  decision 1: the client chooses it. The value is still recorded as `upstream_request_id`.
- **Plain `SET` or `set_config(..., false)` once per connection.** Rejected by ADR-0059
  decision 8: under a transaction-mode pooler the value would reach other clients'
  transactions.
- **SQL comments carrying the identifier (sqlcommenter style).** Rejected as the mechanism.
  A comment on the outer statement does not reach the statements a trigger runs, and
  PL/pgSQL cannot read it, so trace lines could not carry it.
- **Unguarded calls to `victual_trace()`.** Rejected. The arguments, often a
  `jsonb_build_object()` over a row, would be built on every call with tracing off.
- **`RAISE NOTICE` or `RAISE DEBUG`.** Rejected. `NOTICE` is sent to the client by default.
  `DEBUG` is not written to the server log by default.
- **A trace table written by the helper.** Rejected. It rolls back with a failed
  transaction, which is the case a trace exists for. It would also put unredacted
  data in a table that `victual_app` and backups read.
- **Requiring `auto_explain` or `pg_stat_statements`.** Rejected by ADR-0059 decision 5 and
  issue 1158: the server may not allow it.
- **A `403` for a non-administrator's trace header.** Rejected. It would add a response
  the wire does not have today, and tell the caller that tracing exists.

## Acceptance prerequisites

1. **Non-superuser spike.** Against `postgres:15` and `postgres:16`, with the application
   connecting as a role created by `deploy/postgres/roles.sql` and no server
   configuration changed: decision 2's statement and decision 3's helper work. A traced
   transaction writes `victual_trace` lines carrying the request identifier. Decision 5's
   detection reports `auto_explain` absent without an error. The spike's evidence names
   the commit, the command and the log lines.

   **Evidence, 2026-12-27.** The spike is
   [`.devtools/spikes/adr0062-tracing/`](../../.devtools/spikes/adr0062-tracing/README.md),
   at commit `379e97c`, run by the `tracing` job in
   [workflow run 52187041416](https://github.com/datagen24/victual/actions/runs/52187041416)
   against `postgres:15` (15.20) and `postgres:16` (16.16). Its cases 1.1 to 1.4 passed on both versions as `victual_app`, with
   `shared_preload_libraries` and `session_preload_libraries` empty. The prologue tested is
   the one PR 1206 defines. A traced booking wrote, on PostgreSQL 15:

   ```text
   LOG:  victual_trace {"request_id" : "p1t-…", "object" : "spike_bookings_apply", "event" : "enter", "depth" : 1, "txid" : null, …}
   LOG:  victual_trace {"request_id" : "p1t-…", "object" : "spike_stock_written", "event" : "enter", "depth" : 2, "txid" : "758", …}
   ```

   The same prologue requesting plan capture returned `plan_capture=f` without an error.
   The values survived `ROLLBACK TO SAVEPOINT`, including after a failed statement, and
   were gone after `COMMIT`, after `ROLLBACK`, and after a prologue sent outside `BEGIN`.
   Each trace line was followed by a `CONTEXT` entry and a `STATEMENT` entry holding the
   client's statement text, under the server defaults `log_error_verbosity = default` and
   `log_min_error_statement = error`. Decision 3 now describes these entries, and decision 5's
   wrappers keep them out of credential code.
2. **Plan-capture spike.** Against the same servers with `auto_explain` in
   `session_preload_libraries`:
   - With `GRANT SET ON PARAMETER` on every parameter decision 5 requires for the server's
     version (three on PostgreSQL 15, four on 16), an administrator's traced request logs
     the nested plans of a view read inside a trigger, with the request identifier
     visible through `application_name`.
   - With any required grant missing, a traced transaction succeeds without plans and the
     host reports plan capture unavailable. The cases include one missing grant among the
     first three on both versions, and on PostgreSQL 16 only the fourth missing.
   - With `DB_TRACE=all` and no header, no plans are captured.
   - The credential wrapper's mechanism keeps a credential out of the server log. The
     five service cases of decision 5 run against the real services, which this record
     authorizes, so they are issue 1158's test under a release rule. No release offers
     `DB_TRACE=request` or `DB_TRACE=all` until all five pass, both with plan capture and
     with tracing alone. Until then the host accepts only `DB_TRACE=off`, and the pull
     request that adds the tests removes that guard.

   **Evidence, 2026-12-27.** The same run, cases 2.0 to 2.4, passed on both versions. A superuser set `session_preload_libraries = 'auto_explain'` and
   `log_line_prefix = '%m [%p] app=%a '` with `ALTER SYSTEM` and a reload; every case ran
   as `victual_app`.
   - All grants: the prologue returned `plan_capture=t`, and a booking logged six plans
     tagged with the identifier. One is the view read inside the trigger:
     `app=victual/p2a-… LOG:  duration: … ms  plan:` with
     `Query Text: SELECT t.amount FROM spike_stock_totals t WHERE t.product_id = NEW.product_id`.
     Each guarded trace point's `PERFORM` was captured as a nested plan too.
   - One grant missing: each of the first three in turn on both versions, and
     `auto_explain.log_parameter_max_length` alone on PostgreSQL 16. In each case the
     prologue returned `plan_capture=f`, the transaction committed, its log slice held no
     plan, and its trace lines were written. The spike reports capture unavailable through
     that return value; the host's log line is issue 1158's. As a control, an unguarded
     `set_config()` of the missing parameter failed with
     `permission denied to set parameter "auto_explain.log_format"` and its siblings.
   - Tracing on with plan capture not requested: no plan in the slice.
   - Credential wrapper: a session-key lookup bound as a parameter inside a wrapper that sets
     `auto_explain.log_min_duration` to `-1` left no key in the log. The same lookup outside
     the wrapper logged the key in the custom plan's condition, on both versions and with
     `log_parameter_max_length = 0` on 16:
     `"Index Cond": "(session_key = 'key-outside-…'::text)"`.

   The spike covers the session-key wrapper only. That proves the mechanism, and meets the
   bullet as reworded on 2026-12-28. The API-key, password-hash, logout and revocation cases
   named in decision 5 run against the real services under the release rule above.
3. **Off-cost measurement.** With `DB_TRACE=off`, the cost of decision 2's statement per
   transaction and of a guarded trace point per trigger call is measured on one machine,
   with the method and the numbers recorded. Issue 1158's "timing unchanged within noise"
   is the bar.

   **Evidence, 2026-12-27.** Same run as above, with tracing off and the server as found.
   - Method: `pgbench -n -M prepared -c 1 -j 1 -T 10` as `victual_app` over TCP, seven
     interleaved rounds. Costs are medians of the paired per-round differences, with
     minimum and maximum.
   - Transactions: a one-row `INSERT` without the prologue, with an extra `SELECT 1`, and
     with the untraced prologue; a 1000-row `INSERT` whose row trigger has or lacks a
     guarded trace point.
   - Machines: each version ran on its own GitHub-hosted `ubuntu-latest` runner with 4
     CPUs. The server ran in a service container on the same host, and the client was
     `pgbench` 18.7. PostgreSQL 15 ran on an AMD EPYC 7763 and PostgreSQL 16 on an Intel Xeon 6973P-C, so
     the two columns are not comparable with each other.

   | Measure | PostgreSQL 15.20 | PostgreSQL 16.16 |
   |---|---|---|
   | One-row transaction without the prologue | 0.493 ms | 0.416 ms |
   | Prologue, per transaction | +0.137 ms (0.130 to 0.143), +28% | +0.081 ms (0.063 to 0.114), +19% |
   | An extra `SELECT 1` instead, per transaction | +0.122 ms (0.118 to 0.127) | +0.099 ms (0.074 to 0.119) |
   | Prologue minus `SELECT 1` | +0.014 ms (0.008 to 0.021) | −0.009 ms (−0.050 to 0.000) |
   | Run-to-run noise: largest distance of a plain round from its median | 0.005 ms | 0.035 ms |
   | Guarded trace point, one call in a one-row transaction | +0.004 ms (−0.003 to 0.010) | +0.006 ms (−0.016 to 0.018) |
   | Guarded trace point, per trigger call (1000-row statement) | +0.33 µs (0.31 to 0.38) | +0.16 µs (0.11 to 0.21) |

   An earlier run of the same benchmark, at `8c10ae1` in
   [workflow run 52185946070](https://github.com/datagen24/victual/actions/runs/52185946070),
   gave a prologue cost of +0.090 ms on PostgreSQL 15 and +0.094 ms on 16. A second data
   point ran at `379e97c` in a cloud development container: PostgreSQL 16.16, 4 CPUs, an
   Intel Xeon at 2.10 GHz, the server on the same host. It gave +0.075 ms (0.049 to 0.092)
   for the prologue and +0.22 µs per trace point call. The full output is in the spike directory.

   Result against the bar: a guarded trace point is within noise at the transaction level,
   and costs a fraction of a microsecond per trigger call. The prologue is not within
   noise. On every round of both versions it added at least 0.063 ms to a one-row
   transaction, 19% to 28% at the median. Run-to-run noise was at most 0.035 ms. An extra
   `SELECT 1` costs about the same, so the cost is the extra round trip and not the
   `set_config()` work.

   Whole requests, which issue 1158's `run-tests.sh all` bar measures, were not timed.
   Open question 3's answer therefore applied, and the maintainer recorded the tradeoff
   there on 2026-12-28. Met. Issue 1158 times a representative stock booking and an API
   read before and after its change, within issue 1159's bounds.
4. **Open questions 1 to 4** have the maintainer's answers recorded in this record. Met
   2026-12-01. Question 3's condition for prerequisite 3 was met on 2026-12-28.

Implementation evidence beyond these, such as the end-to-end trace of
`POST /stock/products/{id}/consume` and the pgTAP no-op test, belongs to issue 1158's
done-when list.

## Open questions

The maintainer answered all four questions on 2026-12-01. The answers are below.

1. **Upstream identifier policy.** Decision 1 never adopts an incoming `X-Request-Id`. An
   operator whose ingress already assigns identifiers might prefer Victual to adopt them,
   behind a trusted-proxy setting like the one `ReverseProxyAuthMiddleware` relies on.
   Is recording the upstream value enough?

   > **Response (2026-12-01):** Yes. Victual always generates its own identifier and
   > keeps a validated incoming value as `upstream_request_id`, as decision 1 states.
2. **The identifier in the error body.** Adding `request_id` to plan 11's JSON error body
   would let a user quote it in a bug report without reading headers. It moves the wire
   and needs an ADR-0005 decision. Is the response header enough for now?

   > **Response (2026-12-01):** Yes. This record keeps the response header only. A body
   > change is considered separately, under ADR-0005.
3. **Identifier cost when tracing is off.** If prerequisite 3 shows decision 2's statement
   is measurable, should the identifier be set only on traced requests? The cost of that
   choice is that untraced errors and slow plans from a server-wide `auto_explain` lose
   their `application_name` correlation.

   > **Response (2026-12-01):** Keep the identifier in every transaction, subject to
   > prerequisite 3. If the measured overhead is material, the measured tradeoff is
   > recorded here before acceptance.
   >
   > **Tradeoff (2026-12-28):** Prerequisite 3 measured the prologue at +0.137 ms per
   > transaction on PostgreSQL 15 and +0.081 ms on 16, outside run-to-run noise. That is
   > one round trip, the same as an extra `SELECT 1`. The identifier stays in every
   > transaction, for three reasons:
   >
   > - The absolute cost is about 0.1 ms per transaction, small beside ADR-0063's measured
   >   0.6 ms per request and within issue 1159's bounds.
   > - ADR-0063's principal entry point joins the same statement (decision 2). Once issue
   >   1179 lands, every authenticated transaction pays this round trip anyway, and the
   >   identifier adds almost nothing to it.
   > - Skipping it on untraced requests would remove `application_name` correlation from
   >   untraced errors and slow plans while the units move logic into the database, which
   >   is when that correlation helps most.
4. **Plan capture in `all` mode.** Decision 5 keeps credentials out of captured plans by
   starting capture after authentication and wrapping credential code. That relies on
   every credential path being wrapped. Should plan capture instead be limited to
   requests an administrator explicitly asks to trace?

   > **Response (2026-12-01):** Yes. Application-enabled plan capture is limited to
   > requests that send a qualifying `X-Victual-Trace` header. `DB_TRACE=all` keeps
   > guarded trace points and correlation. The credential wrappers stay, because an
   > administrator's traced request can change passwords or manage keys. Decisions 4
   > and 5 carry this answer.

The maintainer also decided decision 4's handling of a header sent by a caller who does
not qualify: it is ignored, the response is unchanged, and the refusal is logged.
