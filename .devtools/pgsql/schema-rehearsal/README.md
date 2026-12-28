# Schema rehearsal

This directory checks that an upgrade from the oldest supported release, `v0.2.0-MVP`, ends with
the schema a fresh install has.
[ADR-0060](../../../docs/adr/0060-views-functions-and-triggers-have-one-source-file-each-applied-after-the-numbered-migrations.md)
decision 8 asks for the comparison. The `schema-rehearsal` job in
[`tests.yml`](../../../.github/workflows/tests.yml) runs it on PostgreSQL 15 and 16.

## What it checks

`rehearse.sh` does the following, connecting as `victual_migrate` for every application step:

1. It builds a database at migration 288 with the `v0.2.0-MVP` code and the
   [upgrade rehearsal](../upgrade-rehearsal/README.md)'s fixture.
2. It upgrades a copy with this tree's `bin/victual-migrate`, twice. The upgrade rehearsal's
   `verify.py` checks the data and proves that it can detect a wrong value.
3. It installs an empty database with this tree.
4. It compares `pg_dump --schema-only` of the two databases. The dump includes owners and
   privileges. Comment lines are removed, and so are the `\restrict` and `\unrestrict` lines,
   which hold a random key. Nothing else is normalized.
5. It changes a function body, a view owner and a function privilege, one at a time, and requires
   the comparison to report each one.
6. It takes a backup as `victual_migrate`, restores it with the commands in the
   [operator manual](../../../docs/manual/operator/backup-restore.md), runs the migrator once, and
   requires the source's schema, owners and privileges.
7. It requires `schema_objects` to record every file under `db/pgsql/schema/`, the `@depends`
   headers to match the catalog, and each migration's `@alters` header to name every table that
   the migration changed (`check-alters.sh`). A wrong header, planted on purpose, must be reported.
8. It logs the mode the migrator chose, one transaction or batches, with the figures and the
   reason.

`interrupt.sh` starts from the same database at migration 288 and upgrades it past the cut-over to
an invented next release, which `next-release.sh` writes: three migrations that alter tables,
and the changed files they need. It does the following:

1. It runs that release in one transaction, for comparison.
2. It runs it in forced batches while the application serves requests and a probe asks for `/login`
   every 50 ms or so.
3. It sends `SIGKILL` while a batch is open after earlier ones have committed. It requires that
   nothing of the open batch is left, and that the next run continues after the last committed one.
4. It sends `SIGKILL` again in the last batch, when every migration number and every file already
   match and only the release's own row in `schema_release` is left.
5. It requires a 503 from `SchemaVersionMiddleware` for every probe until the release completes,
   with that row as the reason in step 4, and a 200 for every probe after it.
6. It compares the schema, owners, privileges, role binding and data of the two databases.

`compare_data.py` does the data comparison. It reads every row of every table, and leaves out the
columns that hold when a row was written, and the surrogate ids of the three cache tables, which
a rebuild numbers again. It prints the list.

`scale.sh` runs the upgrade on a ledger of realistic size, 80 products over 1,000 days booked by the
v0.2.0-MVP services, in one transaction and in batches, and compares the results. CI does not run it,
because growing the ledger takes minutes.


## Running it

The server must be disposable, because `deploy/postgres/roles.sql` resets the passwords of the
server's `victual_migrate` and `victual_app` roles. `PGUSER` is a superuser. The scripts create
and drop databases named `rehearsal1157_*` only.

```bash
git worktree add ../v020 v0.2.0-MVP
composer install --working-dir=../v020 --no-scripts
export PGHOST=127.0.0.1 PGPORT=5432 PGUSER=postgres PGPASSWORD=... REHEARSAL_DISPOSABLE_SERVER=1
.devtools/pgsql/schema-rehearsal/rehearse.sh ../v020 /tmp/schema-rehearsal
.devtools/pgsql/schema-rehearsal/interrupt.sh rehearsal1157_source /tmp/interruption
.devtools/pgsql/schema-rehearsal/scale.sh ../v020 /tmp/scale
```

It needs PHP with `pdo_pgsql`, Python 3.9 or later, and the PostgreSQL client tools of the
server's major version. The output directory holds the log, both dumps and the `verify.py` reports.
