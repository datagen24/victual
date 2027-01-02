# Source-file pass spike

Evidence for acceptance prerequisites 2 and 3 of
[ADR-0060](../../../docs/adr/0060-views-functions-and-triggers-have-one-source-file-each-applied-after-the-numbered-migrations.md)
and [issue 1157](https://github.com/datagen24/victual/issues/1157). The spike builds
throwaway prototypes of the pass's mechanics and runs them against a real server and a
database that `bin/victual-migrate` built from the original application. It changes no application code,
adds no migration and creates no `db/pgsql/schema/` directory. Issue 1157's implementation
owns the real runner, `schema_objects`, `schema_release` and the change to
`SchemaVersionMiddleware`. ADR-0060 records the results under "Acceptance prerequisites".

## Run

CI copies the current spike into a worktree at [the application revision used for the
original comparison](https://github.com/datagen24/victual/commit/244ada84d43ec5764cb335fccd88512bef1c7674).
Use that revision for local runs. Later changes to database ownership and the ledger
generator invalidate the comparison. The upgrade still starts at `v0.2.0-MVP`.

In CI, [spike-adr0060.yml](../../../.github/workflows/spike-adr0060.yml) runs both parts
against `postgres:15` and `postgres:16` service containers, on demand and on pull requests
that change this directory or the workflow. The rehearsal job's ledger size is a
`workflow_dispatch` input. A pull request runs a small ledger.

Against a server you can reach as a superuser, from the repository root, after
`composer install`:

```sh
PGHOST=127.0.0.1 PGPORT=5432 SUPER_USER=postgres SUPER_PASSWORD=… \
    .devtools/spikes/adr0060-source-files/run.sh

git worktree add /tmp/v020 v0.2.0-MVP && (cd /tmp/v020 && composer install --no-scripts)
PGHOST=127.0.0.1 PGPORT=5432 SUPER_USER=postgres SUPER_PASSWORD=… LEDGER_PRODUCTS=80 LEDGER_DAYS=1000 \
    .devtools/spikes/adr0060-source-files/rehearsal.sh /tmp/v020 /tmp/adr0060-rehearsal
PGHOST=127.0.0.1 PGPORT=5432 SUPER_USER=postgres SUPER_PASSWORD=… \
    .devtools/spikes/adr0060-source-files/run-rehearsal-pass.sh /tmp/adr0060-rehearsal
```

The scripts need PHP with `pdo_pgsql`, `psql` 15 or later, `pg_dump`, and `pg_prove` with
the `pgtap` extension on the server. On PHP below 8.4, set `PHP_PREPEND` to a file that
declares `PDO\Pgsql` as a subclass of `PDO`, which `bin/victual-migrate` needs. Each script
creates and drops only databases whose names start with `adr0060_`. The roles that
`roles.sql` and [owner-roles.sql](owner-roles.sql) create are server-wide and stay.

## Prerequisite 2: [run.sh](run.sh)

The superuser creates `adr0060_spike`, runs
[`deploy/postgres/roles.sql`](../../../deploy/postgres/roles.sql) against it, and after
`bin/victual-migrate` has run as `victual_migrate`, runs [owner-roles.sql](owner-roles.sql).
That file creates the seven owner roles of ADR-0063 decision 6 with the prefix `spike_`, plus
two controls. Each owner role is `NOLOGIN NOINHERIT`. `victual_migrate` gets `SET` membership
in each owner role and no `INHERIT`. The file also adds a global default that revokes
`PUBLIC` `EXECUTE` for `victual_migrate` and each owner role. [setup.sql](setup.sql) then
creates the prototype tables `spike_schema_objects` and `spike_schema_drift` as
`victual_migrate`. It also grants the stock owner the two privileges its function needs.

- [privileges.php](privileges.php) probes each operation on a `SECURITY DEFINER` function
  under four sets of schema privileges for the owner. Each probe rolls back.
- [pass.php](pass.php) is the prototype pass for function files, and the committed-state
  check (`--check`). `--observe` reports what two other connections see at each point
  inside the pass's transaction.
- [fixtures/](fixtures/) holds the file versions the cases apply: `v1`, `v1b` (a body
  change), `v2` (a result-type change, and no `REVOKE ... FROM PUBLIC`), and `control` (an
  owner without the global default revoke).
- [tests/requirement6-privileges.sql](tests/requirement6-privileges.sql) is the pgTAP
  draft for ADR-0059 decision 3c requirement 6's privilege checks.
- [locks.php](locks.php) counts locks for the full cut-over pass and for three typical
  releases, and runs the row-type check, on the migrated tree. Every case rolls back.

A case passes when its exit status is the expected one. Negative controls expect a failure
of the check they control.

## Prerequisite 3: [rehearsal.sh](rehearsal.sh) and [run-rehearsal-pass.sh](run-rehearsal-pass.sh)

`rehearsal.sh` builds the source database at migration 288 with the `v0.2.0-MVP` code. It
runs the upgrade rehearsal's own
[generate.php](../../pgsql/upgrade-rehearsal/generate.php) first, then grows the ledger with
[ledger-generator.php](../../pgsql/ledger-generator.php) run against the `v0.2.0-MVP` code. The
script header explains the two adjustments that needs. It then upgrades two copies of the
source, one with and one without the 0292 edit. It compares the schema dumps, the price caches by
content and every other table row by row, and runs a negative control.

`run-rehearsal-pass.sh` runs [upgrade-one-txn.php](upgrade-one-txn.php) on a fresh copy
of the source. That is every pending migration, a cut-over pass and the reconcilers in one
transaction, with the lock count before commit. It then runs [batched.php](batched.php) on a
copy of the upgraded database. That is a cut-over pass in committed batches behind a
`spike_schema_release` row, killed with SIGKILL inside a batch and resumed, then checked
against the schema and caches it started from.

## What the prototypes do not cover

- The batches cover the managed objects only. Batching numbered migrations together with the
  objects they affect, and `SchemaVersionMiddleware`'s 503 for an in-progress row, need issue
  1157's runner. `batched.php --middleware` prints what a prototype check answers and what
  today's middleware checks.
- `@depends` headers, tombstones, pins, image keys and `--allow-object-downgrade` are not
  prototyped.
- The prototype pass handles function files. Views and triggers are applied from the
  catalog's own rendering in `locks.php`, `upgrade-one-txn.php` and `batched.php`.
