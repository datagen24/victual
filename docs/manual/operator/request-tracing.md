# Request tracing

A trace shows what the database did for one request: which triggers ran, in which order, on which
rows. Victual writes it to the PostgreSQL server log. It is off by default
([ADR-0062](../../adr/0062-database-logic-is-traced-per-request-behind-an-operator-switch.md)).

## Before you turn it on

- **A trace holds household data.** It can hold prices that some users may not see, and rows of every
  user. Anyone who can read the server log can read it.
- **On a shared or managed server, its administrator can read the log.** Do not trace there unless that
  is acceptable.
- **Leave `log_parameter_max_length_on_error` at `0`**, its default. With another value, PostgreSQL logs
  the values of a statement that fails, and those can include the hash of a password or key.
- **Do not combine it with `DISABLE_AUTH` on a network you do not trust.** With authentication off, every
  request acts as an administrator, so anyone who reaches Victual can start a trace.

Victual stops tracing while it reads or writes a password, a session or an API key.

## Trace one request

1. Set [`DB_TRACE`](../configuration.md#database) to `request` and restart Victual.
2. Send the request as an administrator, with the header `X-Victual-Trace: on`:

   ```bash
   curl -i -X POST https://victual.example.com/api/stock/products/1/consume \
     -H "VICTUAL-API-KEY: $KEY" -H "X-Victual-Trace: on" \
     -H "Content-Type: application/json" -d '{"amount": 1}'
   ```

3. Read `X-Request-Id` in the response, and search the PostgreSQL server log for it.

Each trigger that ran has a line that starts with `victual_trace`. It names the trigger, the table and
the row, how deeply the triggers are nested, and the time. PostgreSQL adds a `CONTEXT` and a `STATEMENT`
line to each one.

Victual's own log has one line for each traced request, `Traced a request`, with the identifier, the
path, the status and the user.

The header works for the session and the API keys of a user who holds `ADMIN`. It never works for an
OAuth access token or for a special-purpose key, such as the one of the calendar feed. A request that
does not qualify is answered as usual, and Victual's log has a warning. A browser page on another
origin cannot send the header.

Only statements inside a transaction are traced. Every change is in one. Most reads are not.

## Trace everything

`DB_TRACE` set to `all` traces every request and every command in `bin/`. It writes many lines on a busy
server. Use it for a client that cannot send the header, and turn it off again.

## Add query plans

With PostgreSQL's `auto_explain`, a request that an administrator sends with the header also logs the
plan of every statement, including those inside triggers. Setting `DB_TRACE` to `all` does not do that
by itself.

A PostgreSQL superuser sets it up. Replace `victual` and `victual_app` with your database and the
application's login:

```sql
ALTER DATABASE victual SET session_preload_libraries = 'auto_explain';
GRANT SET ON PARAMETER auto_explain.log_min_duration, auto_explain.log_nested_statements,
    auto_explain.log_format TO victual_app;
```

PostgreSQL 16 and later need one more:

```sql
GRANT SET ON PARAMETER auto_explain.log_parameter_max_length TO victual_app;
```

The first statement applies to new connections, so restart a connection pooler if you use one. If one of
these is missing, the request is traced without plans, and Victual's log says `Plan capture was
unavailable`.

A plan does not hold the request identifier. To match the two, do one of these:

- Add `%a` to `log_line_prefix`. Every line then shows `victual/` and the identifier.
- Set `log_destination` to `jsonlog`, which records it as `application_name`.

If you use `auto_explain` for the whole server, for example with `log_min_duration = 500ms`, it logs slow
statements whether or not Victual traces. A slow session lookup is then logged with the hash of the
session key.

## When there are no lines

- **`log_min_messages` is `fatal` or `panic`.** PostgreSQL then drops the lines. Victual's log says so.
- **The request changed nothing that has a trace point.** So far, the triggers that a stock booking
  runs have them.
- **You want fewer lines.** `log_min_error_statement` set to `fatal` drops the `STATEMENT` lines. It
  drops them for real errors as well, and a superuser has to set it.

## Find slow functions and triggers

`pg_stat_statements` adds up time over many requests. Victual works the same with and without it, and
never reads it. Its view can hold values from statements, so treat it like the log.

1. Add `pg_stat_statements` to `shared_preload_libraries`, and set `pg_stat_statements.track` to `all`,
   which includes statements inside functions. Restart PostgreSQL.
2. Run `CREATE EXTENSION pg_stat_statements;` as a superuser in a database of your own.
   `bin/victual-migrate` stops at objects in the `public` schema that are not Victual's, unless an
   extension owns them.
3. List the statements that took the most time:

   ```sql
   SELECT calls, round(total_exec_time) AS total_ms, round(mean_exec_time::numeric, 2) AS mean_ms,
          toplevel, left(query, 100) AS query
   FROM pg_stat_statements ORDER BY total_exec_time DESC LIMIT 20;
   ```

Rows where `toplevel` is false ran inside a function or trigger. For the time of each function, set
`track_functions` to `pl` and read `pg_stat_user_functions`.
