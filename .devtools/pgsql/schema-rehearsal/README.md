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

`inventory.sh` lists every view, function and trigger in schema `public` with the migrations that
defined it. `inventory.txt` is its output, and `--check` compares the two. A migration that adds,
replaces or drops an object regenerates the file:

```bash
.devtools/pgsql/schema-rehearsal/inventory.sh /tmp/inventory > .devtools/pgsql/schema-rehearsal/inventory.txt
```

## Running it

The server must be disposable, because `deploy/postgres/roles.sql` resets the passwords of the
server's `victual_migrate` and `victual_app` roles. `PGUSER` is a superuser. The scripts create
and drop databases named `rehearsal1157_*` only.

```bash
git worktree add ../v020 v0.2.0-MVP
composer install --working-dir=../v020 --no-scripts
export PGHOST=127.0.0.1 PGPORT=5432 PGUSER=postgres PGPASSWORD=... REHEARSAL_DISPOSABLE_SERVER=1
.devtools/pgsql/schema-rehearsal/inventory.sh /tmp/inventory --check
.devtools/pgsql/schema-rehearsal/rehearse.sh ../v020 /tmp/schema-rehearsal
```

It needs PHP with `pdo_pgsql`, Python 3.9 or later, and PostgreSQL client tools no older than the
server. The output directory holds the log, both dumps and the `verify.py` reports.
