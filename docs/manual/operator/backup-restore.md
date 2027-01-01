# Backup and restore

Back up PostgreSQL and, when `FILE_STORAGE` is `filesystem`, the uploaded files.
Victual has no `bin/victual-*` backup command. Test a restore against a disposable database
before relying on it for a household's data.

## What to back up

- **Always: the PostgreSQL database.** Every household fact — stock, bookings, recipes,
  users, label identities, and (with `FILE_STORAGE` `database`) every uploaded file — lives
  there. An ordinary `pg_dump` captures all of it in one consistent snapshot:

  ```
  pg_dump -Fc --exclude-table-data=victual_auth.principal_context -h <DB_HOST> -p <DB_PORT> -U victual_migrate <DB_NAME> > victual.dump
  ```

  The table it leaves empty says who each running transaction acts for, which means nothing on
  another server. A dump that has its rows restores as well, and the migrator removes them.

  Take it as `victual_migrate`, the [role that owns the schema](../../../deploy/README.md#database-roles).
  The application role `victual_app` could take it up to migration 321. From migration 322 on
  it cannot: the dump stops with "permission denied" on a table or schema in `victual_auth`. **Change a backup
  job that uses `victual_app` before you upgrade past 321**, and check that the first backup
  after the upgrade succeeded.

  This is the reason [Configuration](../configuration.md#file-storage) recommends
  `FILE_STORAGE` `database` for a deployment that wants one backup stream rather than two
  that can disagree.

- **Only with `FILE_STORAGE` `filesystem`: the storage directory.** Uploaded files sit
  outside the database, below `<data path>/storage`. Back this up alongside the database
  dump, taken close enough in time that a file referenced by a row in one is not missing
  from the other — a filesystem snapshot taken atomically with the `pg_dump`, or a brief
  write-pause around both, avoids that race. This directory does not exist at all when
  `FILE_STORAGE` is `database`.

- **Not part of application state:** `VIEWCACHE_PATH`'s contents (compiled templates and
  caches — safe to delete and rebuild at any time) and `data/config.php` itself, which is
  configuration you set rather than data the application produced. Keep a copy of the
  latter for convenience, not because losing it loses household data.

## Restoring

Stop the application, and stop the label workers with it. A worker never writes to the
database directly: it claims jobs and reports outcomes over Victual's HTTP API, and the
application performs the writes. Stopping the application is what stops the writes, and
stopping the workers is what stops them retrying against one that has gone away.

Create an empty target database, then prepare it for the database roles before restoring.
Roles belong to the PostgreSQL server, not to a database, so a dump does not carry them,
and the dump includes a statement that gives the `public` schema to `victual_migrate`. Run
[`deploy/postgres/roles.sql`](../../../deploy/postgres/roles.sql) against the new database
as a superuser, with the passwords in psql's environment as its header describes:

```
MIGRATE_PASSWORD=... APP_PASSWORD=... psql -v ON_ERROR_STOP=1 -h <DB_HOST> -p <DB_PORT> -U <superuser> -d <DB_NAME> -v db=<DB_NAME> -f deploy/postgres/roles.sql
```

It creates each of the nine roles that the server does not have yet, makes `victual_migrate` the
owner of the `public` schema, and gives `victual_app` its grants. If the deployment uses other
role names, give the script the same ones ([Configuration](../configuration.md#database)). A
dump names the roles, so they must be the ones the dump was made with.

Restore as `victual_migrate`, the role that owns the schema. The application role cannot do
it, because it may not create objects in `public`. Do not run the migrator before restoring:
the custom-format dump contains the schema, so pre-created tables cause "relation already
exists" errors.

```
pg_restore -l victual.dump | grep -Ev ' DEFAULT ACL | victual_(auth|access|stock|household|catalog|labels|events)_owner$| TRIGGER public api_keys pin_service_key ' > restore-list.txt
pg_restore --exit-on-error -L restore-list.txt -h <DB_HOST> -p <DB_PORT> -U victual_migrate -d <DB_NAME> victual.dump
```

Use `pg_dump` and `pg_restore` of the server's own major version. A newer `pg_restore` can stop on
a PostgreSQL 15 or 16 server with "unrecognized configuration parameter "transaction_timeout"".

The first command leaves out the dump's default privileges, which `roles.sql` has already set.
PostgreSQL 16 does not let `victual_migrate` set them for the other roles, and without the list the
restore stops with "permission denied to change default privileges".

From migration 324 on it also leaves out the functions that belong to the seven owner roles. They may
not create anything outside a migration, so the restore would stop with "permission denied for schema
victual_auth". The migrator, which you run next, creates them from its own files. If the deployment
uses other role names, use those in the expression.

From migration 334 on, the list also omits the `pin_service_key` trigger on `api_keys`.
The trigger calls `victual_auth.pin_service_key()`, one of the omitted functions.
The migrator recreates the function and then the trigger.

Without `roles.sql`, the restore stops with "must be owner of schema
public". As `victual_app`, it stops with "permission denied for schema public". The
[0.5.0 restore drill](../../releases/0.5.0-restore-drill.md) observed all three. That drill took its
dump as `victual_app`, which worked in 0.5.0.

Restore the storage directory (if used) to `<data path>/storage`, then apply any migrations
required by the installed version. Run the migrator as `victual_migrate`: from a source
install with `php bin/victual-migrate`, or in the container deployment by starting the pod,
whose `migrate` initContainer runs the same command from the `victual-migrate` image. On a
restore of the same version it prints `Schema is up to date at migration <n>.`

It also logs once that the application role could change the migration runner's records. A restore
gives the role those permissions, and this run takes them back, so do not skip it. For each function
the restore left out it logs that the function "was dropped", and creates it.

```
php bin/victual-migrate
```

Resume the application and workers only after the restore and migrations succeed. The application
logs in as `victual_app` and refuses to serve as any other role, so `DB_USER` must not still name the
one you restored with.
An application that finds the schema out of date refuses to serve rather than
guessing, which is the same refusal [Updating and migrations](updating-migrations.md)
describes for an ordinary upgrade.

## What this does not cover

Point-in-time recovery, replication, and continuous backup are properties of how you run
PostgreSQL itself (streaming replication, WAL archiving, a managed provider's own backup
service) rather than anything Victual configures or is aware of. Choose those the way you
would for any other PostgreSQL-backed application.

## SQLite source reference errors

`bin/victual-db-import` checks stock location references, and every product reference
(location, purchase unit, stock unit, consume unit, price unit, product group), in the
SQLite source before replacing target data. Each error names affected row, product, and
reference identifiers and includes a query listing every invalid reference.

A dangling product reference answers with every affected column at once, not one at a
time. Repair every column the error names before retrying, rather than discovering the
next one only on the next run. Back up the source, choose an explicit repair for each
reference, and retry. `--force` does not bypass either check. Null stock locations and
deleted locations in booking history remain valid input.

A stored `0` in a product's consume unit or price unit is read as "unset", the same as
NULL. Upstream Grocy has always treated `0` that way for these two columns (its own
migrations 0210 and 0219). A legacy source storing `0` there imports normally, with both
columns landing NULL in the target rather than being refused as a dangling reference. No
other product reference column carries this meaning - a `0` or dangling value anywhere else
is refused.

## SQLite source stock amount errors

`bin/victual-db-import` also checks for a negative `stock.amount` in the SQLite source
before replacing target data, since the target schema refuses one outright
(`stock_amount_non_negative_check`; see [issue #492](https://github.com/datagen24/victual/issues/492)).

A residue within the same small tolerance of zero the application already treats as zero
elsewhere (a value such as `-2.7e-17` that float arithmetic can leave behind) is imported
as exactly `0`, not refused. It is close enough to zero that it is zero, the same rule the
application's own stock comparisons apply. A stock amount of exactly zero, whether it
started that way or was translated from a residue, is always valid input.

Anything more negative than that - a genuine negative amount, such as `-1` - is refused
rather than imported. The error names the affected row count and includes a query listing
every such row (id, product, stock entry, and amount). Back up the source, decide what
each affected row should actually hold, apply that repair to the source, and retry.
`--force` does not bypass this check, and it never clamps a genuine negative value to zero
on your behalf - only an explicit repair changes what is imported.

Preflight and copying read one source snapshot. A copy failure rolls back target
truncation and copied rows. The CLI migrates the target schema before importing; an
import refusal does not roll back that earlier schema migration.
