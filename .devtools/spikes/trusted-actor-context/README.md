# Trusted actor context spike

Evidence for [ADR-0063](../../../docs/adr/0063-a-transactions-principal-is-established-once-through-gated-database-entry-points.md)
and [issue 1179](https://github.com/datagen24/victual/issues/1179). The spike builds the
mechanism the ADR proposes against stand-in tables and attacks it from the application login
role. It is not the production implementation, and its tables are not Victual's schema.

## Run

```sh
VERSIONS="15 16" .devtools/spikes/trusted-actor-context/run.sh
```

It needs Docker and a `psql` and `pgbench` client of version 15 or later. For each PostgreSQL
version it:

1. starts `postgres:<version>` and creates two databases on the one server, `spike_a` with the
   role prefix `victual_` and `spike_b` with `hh2_victual_`;
2. provisions the roles as the superuser ([provision.sql](provision.sql));
3. installs the mechanism as `<prefix>migrate` in one transaction ([install.sql](install.sql))
   and loads [fixture.sql](fixture.sql);
4. runs [probes.sql](probes.sql) as `<prefix>app`, the login role, never as a superuser;
5. tries to establish a principal as the superuser and as the migrating role;
6. drops and recreates a `SECURITY DEFINER` function as the migrating role with no `REVOKE`
   ([recreate.sql](recreate.sql)) and checks it as the login role ([recheck.sql](recheck.sql));
7. puts PgBouncer in transaction mode with a pool of one in front of `spike_a`, runs two
   clients in turn, and checks that the second client's transaction lands on the same
   server backend and sees no principal;
8. measures four transaction shapes with `pgbench`.

A failed probe stops the script with a non-zero exit. `KEEP=1` leaves the containers running.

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

Probe numbers refer to `results.txt`; a later edit of `probes.sql` renumbers them.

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
- One host, one run, no repeated trials: the cost figures show an order of magnitude only.
