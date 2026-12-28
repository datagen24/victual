# Trusted actor context spike

Evidence for [ADR-0063](../../../docs/adr/0063-a-transactions-principal-is-established-once-through-gated-database-entry-points.md)
and [issue 1179](https://github.com/datagen24/victual/issues/1179). The spike builds the
mechanism the ADR proposes against stand-in tables and attacks it from the application login
role. It is not the production implementation, and its tables are not Victual's schema.

## Run

In CI, the [`spike` job](../../../.github/workflows/spike-adr0063.yml) runs the spike on
PostgreSQL 15 and 16, one runner per version. It runs on demand and on pull requests that
change this directory or the workflow, and uploads the output as an artifact.

Locally:

```sh
VERSIONS="15 16" .devtools/spikes/trusted-actor-context/run.sh
```

It needs Docker, and a `psql` and `pgbench` client of version 16 or later: the joint prologue
probes bind parameters with `\bind`. [`run.sh`](run.sh) lists its settings. For each
PostgreSQL version it:

1. starts `postgres:<version>` and creates two databases on the one server. `spike_a` uses the
   default `DB_ROLE_PREFIX`, `victual_`. `spike_b` uses `hh2_victual_`, and names two owner
   roles one by one: `DB_ROLE_STOCK_OWNER=hh2_pantry_owner` and
   `DB_ROLE_LABELS_OWNER=hh2_print_owner`;
2. provisions the nine roles of ADR-0063 decision 7 as the superuser
   ([provision.sql](provision.sql)), resolving each name with [names.sql](names.sql);
3. records the names as the migrating role with [bind.sql](bind.sql), the stand-in for the
   migration runner's role binding;
4. installs the mechanism as the migrating role in one transaction ([install.sql](install.sql)),
   taking every role name from the binding, and loads [fixture.sql](fixture.sql);
5. runs [probes.sql](probes.sql) as the application login role, never as a superuser;
6. tries to establish a principal as the superuser, as the migrating role, as the login role
   with `BYPASSRLS`, and as the login role holding `INSERT` on the context table;
7. runs the host's start check ([startcheck.sql](startcheck.sql)) as the login role, the
   superuser, the migrating role, an unrelated login role, and the login role made unsafe in
   each of the two ways above;
8. runs the binding again with a bad configuration in turn: a name that is not a valid
   identifier, two purposes on one role, an owner role that can log in, an owner role with
   `INHERIT`, a renamed role. Each run must stop and leave the binding unchanged. A run with
   the rebind flag then records the renamed role;
9. drops and recreates a `SECURITY DEFINER` function as the migrating role with no `REVOKE`
   ([recreate.sql](recreate.sql)) and checks it as the login role ([recheck.sql](recheck.sql));
10. puts PgBouncer in transaction mode with a pool of one in front of `spike_a`, runs two
    clients in turn, and checks that the second client's transaction lands on the same
    server backend and sees no principal;
11. measures the read path with ADR-0062's method (below), then the four transaction shapes
    of 2026-12-01.

A failed case stops the script with a non-zero exit. `KEEP=1` leaves the containers running,
and `SKIP_BENCH=1` skips both measurements.

### What the stand-ins add for the 2026-12-27 answers

- **Special-purpose key.** `api_keys.key_type` takes `ApiKeyService`'s values.
  `establish_special_key()` reads the package `special-key/<key type>` at version 0 and records
  a `special_key` principal with no user. The fixture's label-renderer package version 0 holds
  `LABEL_ARTIFACTS_ATTACH` and `LABEL_RENDER_REQUESTS_READ`; a version 1 with `ADMIN` exists
  to show that version 0 is the one read. The key's owner holds `ADMIN`.
- **Events owner.** `victual_events.outbox` and a registry of event types, each naming its area.
  The events owner holds `INSERT` on the outbox and `SELECT` on the registry, and nothing else.
  `record_integration_event(type, version, payload)` is the single entry point as decision 6
  writes it. `record_stock_event()` and `record_labels_event()` are one entry point per area,
  each executable by that area's owner alone. All three write through an internal `append()`
  that only the events owner can execute.
- **A flawed area function.** `stock_flawed(sql)` runs any statement as the stock owner. It
  stands for a bug in one area's code, which is what the owner-role split bounds, and the
  outbox probes use it to act as the stock owner.
- **The start check** applies `record()`'s step 1 conditions to the session role and compares
  the role with the configured application role. It takes that name from the host's
  configuration, so a role that cannot read `victual_auth` still gets a named cause.

### Read-path method

The same method as ADR-0062 prerequisite 3, in
[`.devtools/spikes/adr0062-tracing/`](../adr0062-tracing/README.md#prerequisite-3-method):
`pgbench -n -M prepared -c 1 -j 1 -T 10` as `victual_app` over TCP, seven interleaved rounds,
and [summarise.py](summarise.py) reports the median, minimum and maximum of the paired
per-round differences. Between rounds the superuser truncates the context table and vacuums
it and the notes table. Each transaction reads one row of `public.notes` by primary key.

| Script | Transaction |
|---|---|
| [bench-read-plain.sql](bench-read-plain.sql) | `BEGIN`, the read, `COMMIT` |
| [bench-read-roundtrip.sql](bench-read-roundtrip.sql) | The same with a `SELECT 1` after `BEGIN` |
| [bench-read-prologue.sql](bench-read-prologue.sql) | The same with ADR-0062's untraced prologue after `BEGIN` |
| [bench-read-joint.sql](bench-read-joint.sql) | The same with the joint prologue: ADR-0062's two `set_config()` calls and `establish_session()` in one statement |
| [bench-read-separate.sql](bench-read-separate.sql) | ADR-0062's prologue, then `establish_session()` as a second statement |
| [bench-read-policy.sql](bench-read-policy.sql) | The joint prologue, and the read filtered by one `holds()` call, as the read-policy function would |

The cost of establishing a principal on a read path is `read-joint − read-prologue`: what the
principal adds to the statement ADR-0062 already sends. `read-prologue − read-plain` is
ADR-0062's prologue cost, measured again here on a read, on the same runner.

## Results, 2026-12-28

Run by [workflow run 52322259342](https://github.com/datagen24/victual/actions/runs/52322259342)
with the spike files at `c9c2b2f`, checked out as that branch merged with `master` at
`2793afa` (merge commit `f95cb6a`). The full output is
[results-2026-12-28-pg15.txt](results-2026-12-28-pg15.txt) and
[results-2026-12-28-pg16.txt](results-2026-12-28-pg16.txt). A second run, at `c9c2b2f` in a
cloud development container with Docker (4 CPUs, Intel Xeon at 2.80 GHz, `psql` 16.16), passed
the same cases on both versions:
[results-2026-12-28-local.txt](results-2026-12-28-local.txt).

| Environment | PostgreSQL 15 | PostgreSQL 16 |
|---|---|---|
| Server | 15.20, image `postgres@sha256:5d4ebd8c…` | 16.16, image `postgres@sha256:8c56a5f8…` |
| Runner | GitHub-hosted `ubuntu-latest`, 4 CPUs, AMD EPYC 7763 | The same, 4 CPUs, AMD EPYC 9V74 |
| Client | `psql` and `pgbench` 18.7 | The same |
| Pooler | PgBouncer 1.26.1, image `edoburu/pgbouncer@sha256:60da975e…` | The same |

Every case passed on both versions and in both databases: 177 probes in `probes.sql` per
database, and 19 cases in `run.sh` per database, plus the pooling check. The two versions
gave the same results; only the order of probes 64 to 73 differs, because they follow the
catalog's row order. Probes 1 to 63 are the 2026-12-01 probes of the same number. The
2026-12-01 probes 64 to 86 are now 64 to 87: `establish_special_key()` adds one function to
the `SECURITY DEFINER` check. Probes 88 to 177 are new.

| Claim | Where | Result |
|---|---|---|
| The joint prologue, one bound-parameter `SELECT` after `BEGIN`, sets ADR-0062's two values and establishes the principal, in either order | probes 88, 89, 92 | as stated |
| After it, a rollback to a later savepoint keeps both, and a second establishment is refused | 90, 91 | `VC002` |
| A joint prologue naming an expired session fails whole, aborts the transaction, and leaves nothing behind | 93 to 95 | `VC004`, then `25P02` |
| `establish_special_key()` records a `special_key` principal with no user and no service account, holding package version 0 of its key type | 96 to 98 | as stated |
| It holds none of its owner's leaves, and not the `ADMIN` of package version 1 | 99 | as stated |
| It writes inside its package and nowhere else, and it cannot replace or be replaced by another principal | 100 to 104 | `42501`, `VC002` |
| An expired special key, a key type with no version 0, a user-issued key and a missing key are refused by `establish_special_key()` | 105 to 108 | `VC004` |
| A special key is refused by `establish_api_key()` | 109 | `VC004`, a spike choice |
| A labels write records its event through the labels entry point, written as the events owner; the stock owner records a stock event | 110, 111 | as stated |
| The stock owner cannot record a labels event through the per-area entry point, call the labels one, call `append()` or write the outbox | 112 to 115 | `42501` |
| An event with no version, an unregistered version or an unregistered type is refused | 116 to 118, 120 | `22023` |
| The login role cannot call an event entry point | 119 | `42501` |
| **The single `record_integration_event()` as decision 6 writes it accepts a labels event from the stock owner**: inside it `current_user` is the events owner and `session_user` the login role | 121 | accepted: the gap is shown, the probe asserts it |
| Seven owner roles bound, each `NOLOGIN NOINHERIT`, member of no role, out of the login role's reach, with no `CREATE` on any of the three schemas | 122 to 161 | as stated |
| The outbox functions are `SECURITY DEFINER` with `search_path = pg_catalog, pg_temp` and closed to `PUBLIC` | 162 to 168 | as stated |
| The events and labels owners hold exactly their table privileges; no other owner can write the outbox; the owners with no unit hold nothing | 169 to 177 | as stated |
| A superuser, the migrating role acting as the auth owner, the login role with `BYPASSRLS`, and the login role holding `INSERT` on the context table are refused at establishment | `run.sh` | `VC005` |
| The start check: the login role is ready; it names the cause for the superuser, `BYPASSRLS`, the migrating role, an unrelated login role and the login role that can write the context table | `run.sh` | `ready` once, `not ready: …` five times |
| The runner stops on an invalid name, two purposes on one role, an owner role that can log in, an owner role with `INHERIT`, a renamed role, and a new name without the rebind flag, and leaves the binding unchanged each time | `run.sh` | stops, binding unchanged |
| With the rebind flag the binding records the renamed role, and the outbox entry point still runs, as the renamed owner | `run.sh` | as stated |
| `spike_b`'s binding holds `hh2_pantry_owner` and `hh2_print_owner`, and every other role keeps the prefix `hh2_victual_` | `run.sh` | as stated |

The probes and checks of 2026-12-01 passed again unchanged. The 2026-12-01 table below holds
for this run too, with its probe numbers above 63 moved up by one.

Read-path cost, by the method above. Medians of the paired per-round differences, with
minimum and maximum; percentages are of the plain read.

| Measure | PostgreSQL 15.20 | PostgreSQL 16.16 |
|---|---|---|
| Plain read transaction | 0.350 ms | 0.232 ms |
| ADR-0062's prologue on this read | +0.121 ms (0.116 to 0.123), +35% | +0.087 ms (0.078 to 0.092), +38% |
| An extra `SELECT 1` instead | +0.105 ms (0.103 to 0.115) | +0.079 ms (0.074 to 0.085) |
| Establishing a principal inside that prologue | +0.175 ms (0.171 to 0.183) | +0.184 ms (0.181 to 0.191) |
| The joint prologue in all | +0.297 ms (0.291 to 0.301), +86% | +0.271 ms (0.267 to 0.274), +116% |
| Establishing as a second statement instead of inside the prologue | +0.248 ms (0.237 to 0.252) more | +0.216 ms (0.193 to 0.240) more |
| One `holds()` call in the read | +0.224 ms (0.217 to 0.232) | +0.237 ms (0.217 to 0.254) |
| Joint prologue and one `holds()`, in all | +0.518 ms (0.516 to 0.525), +149% | +0.507 ms (0.485 to 0.525), +219% |
| Run-to-run noise: largest distance of a plain round from its median | 0.005 ms | 0.013 ms |

The 2026-12-01 shapes at four clients gave 0.738 ms for today's shape and 1.497 ms with
establishment and one `holds()` on PostgreSQL 15, and 0.532 ms and 1.225 ms on 16, so about
0.7 ms more on these runners. Eleven context rows were left after the benchmarks, one per
exited backend, as before.

## Results, 2026-12-01

Run with the spike files at commit `b8fc6680`, on a branch from `master` at `25ff4489`. The
full output is [results.txt](results.txt).

| Environment | Value |
|---|---|
| Servers | PostgreSQL 15.20 and 16.16, Docker images `postgres:15` (`sha256:868b5ee2…`) and `postgres:16` (`sha256:ce811508…`) |
| Pooler | PgBouncer 1.26.1, image `edoburu/pgbouncer` (`sha256:8638aa56…`) |
| Client | `psql` and `pgbench` 16.15, Ubuntu 24.04, 4 CPUs, containers on the same host |

Every probe passed on both versions and with both prefixes: 86 in `probes.sql` per database,
plus the two refusals, the recreate check and the pooling check.

| Claim | Probe | Result |
|---|---|---|
| A missing principal fails closed, with or without a transaction id | 4 to 7 | `VC001` |
| A second assignment in a transaction is refused, for another user and for the same user | 9, 10 | `VC002` |
| Establishing inside a savepoint is refused, as a raw statement and inside a PL/pgSQL exception block | 12, 14 | `VC003` |
| `ROLLBACK TO` leaves no principal behind, and a savepoint kept open after it still refuses | 13, 15 | `VC001`, `VC003` |
| Rolling back to a savepoint taken after establishment keeps the actor and opens no window to replace it | 21 to 23 | actor unchanged, `VC002` |
| The login role cannot insert, update or delete the context row or call the internal writer | 17 to 20 | `42501` |
| Temporary tables named like the context, the sessions, the users and the permission rows are not read | 24 to 31 | actor and leaves unchanged |
| Control: a function without `search_path` and with unqualified names is shadowed by the same temporary table | 32 | shadowed |
| `victual.user_id`, another custom setting and a hostile `search_path` do not change the actor | 33, 34 | unchanged |
| Nothing carries over to the next transaction on the same connection, committed or rolled back | 35, 36 | `VC001` |
| A read-only transaction cannot establish | 37 | `25006` |
| Two keys of one user each receive only their own leaves, on the read check and on the write | 38, 39, 43, 44 | as stated |
| A key listing a leaf its owner lacks gains nothing from it | 47 | as stated |
| Replacing the ceiling or principal type after establishment is refused | 40 to 42, 51 | `VC002` |
| A read-only key cannot write even where its owner could | 45, 46 | `42501` |
| A service credential holds its package version's leaves, none of the provisioning user's, and writes as the service account | 48 to 50 | as stated |
| Disabled, expired and revoked credential references are refused | 52 to 55 | `VC004` |
| Privileges: no direct write, no `CREATE` for the login or owner roles, no `PUBLIC` `EXECUTE`, owner roles `NOLOGIN NOINHERIT` with no membership, exact owner table privileges | 56 to 86 | as stated |
| A superuser and the migrating role (as the owner) are refused | run.sh | `VC005` |
| A dropped and recreated function has no `PUBLIC` `EXECUTE` | run.sh | ACL `{<prefix>migrate=X/<prefix>migrate}` |
| Through transaction-mode PgBouncer, the next client on the same backend sees no principal | run.sh | `VC001` |

Probe numbers in this section refer to `results.txt`; a later edit of `probes.sql`
renumbers them.

Cost, `pgbench -c 4 -j 2 -T 10` over a direct connection as `victual_app`:

| Transaction | PostgreSQL 15 | PostgreSQL 16 |
|---|---|---|
| `set_config('victual.user_id', …, true)` and `SELECT 1` (today's shape) | 0.495 ms | 0.498 ms |
| Assign a transaction id and `SELECT 1` | 0.529 ms | 0.520 ms |
| `establish_session` and one `holds()` | 1.128 ms | 1.119 ms |
| The same with `synchronous_commit = off` | 1.255 ms | 1.282 ms |

Assigning a transaction id and committing it cost about 0.03 ms here, and asynchronous
commit did not help. The added 0.6 ms is the work in the PL/pgSQL functions: the role check,
the delete and insert, the `xmin` check and the permission query. These containers' storage
was not characterised, so the commit cost on a production volume may be higher.

Ten rows were left in the table after each run: one per backend that established a principal
and then exited. A backend removes only its own earlier rows, so rows of exited backends stay
until a backend with the same process id establishes again. The ADR adds a sweep for them.

## Limits

- The stand-in tables have only the columns the mechanism reads. The real effective-permission
  query is `user_permissions_resolved` and, after ADR-0057, its group and package sources.
- The probes are a `psql` script with notices, not pgTAP. The ADR specifies the pgTAP files.
- The 2026-12-01 cost figures come from one host, one run and no repeated trials, so they show
  an order of magnitude only. The read-path figures are seven paired rounds on one runner per
  version. The two runners had different CPUs, so the columns are not comparable with each
  other, nor with ADR-0062's figures, which came from other runners.
- The start check and the runner's binding are SQL stand-ins for host and runner code. The
  host's check and the PHP runner are issue 1179's work.
- The outbox, its registry and the special-key package are stand-ins with one key type and
  two event types.
