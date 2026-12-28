# Migrations

Schema and data migrations, applied in number order by
`Victual\Services\DatabaseMigrationService`. The number recorded in the `migrations` table is
a migration's identity; the file suffix only selects which file supplies that number for an
engine.

## File names

| Pattern | Meaning |
|---|---|
| `NNNN.sql` | Portable SQL. Above 0265 it runs on PostgreSQL only, the same as `NNNN.pgsql.sql`. |
| `NNNN.pgsql.sql`, `NNNN.sqlite.sql` | Engine-specific SQL. When a portable file of the same number exists, the engine-specific file replaces it for that engine. |
| `NNNN.php` | Portable PHP, executed inside `DatabaseMigrationService`. |
| `NNNN.pgsql.php` | PHP for one engine. |
| `8888.php` | `DatabaseMigrationService::DOALWAYS_MIGRATION_ID`: runs on every migration run, not once. |

A file whose name does not parse, or whose suffix does not name a real engine, stops the
run instead of being skipped. `DatabaseMigrationService::GetMigrationFiles()` enforces
that rule at runtime.

## Number ranges

- **0001–0255** are SQLite-only history. PostgreSQL does not run them. An empty
  PostgreSQL database loads the squashed schema in [db/pgsql/baseline/](../db/pgsql/README.md)
  and records those numbers instead. `DatabaseMigrationService::BASELINE_MIGRATION_ID` is
  the last number the baseline stands in for.
- **0256–0265** are a matched two-engine set under
  [ADR-0004](../docs/adr/0004-engine-specific-migrations.md). A lone engine-specific file
  carries `@engine-exclusive`, and an engine-specific file that shadows a portable one
  carries `@overrides-generic`. The differential suite still replays this range, so it is
  not rewritten.
- **0266 and above** are PostgreSQL-only under
  [ADR-0008](../docs/adr/0008-postgresql-only-runtime-engine.md).
  `DatabaseMigrationService::SQLITE_FROZEN_MIGRATION_ID` is 0265, and a `.sqlite.sql` file
  above it is refused.

- **0322** is the cut-over of
  [ADR-0060](../docs/adr/0060-views-functions-and-triggers-have-one-source-file-each-applied-after-the-numbered-migrations.md).
  From there on, views, functions and triggers have one file each under
  [db/pgsql/schema/](../db/pgsql/README.md#changing-a-view-function-or-trigger), and a change to
  one of them needs no migration. Migrations above 0322 change tables and data only.

## Adding a migration

1. Claim the next number in [RESERVATIONS.md](RESERVATIONS.md) before writing the file.
   That file explains why the sequence above the baseline must have no gaps in a
   mergeable tree, and why a number is never reused.
2. Write `NNNN.pgsql.sql`, `NNNN.sql`, or `NNNN.pgsql.php`.
3. Declare every table it changes in a header, `-- @alters stock, stock_log`, or `none`. The runner drops
   the views that read those tables before the migration runs, and creates them again after.
4. Use no view, function or trigger that has a file under `db/pgsql/schema/`. Its definition at
   that moment depends on the release the database came from. Write the SQL out instead.
5. If the migration writes a table whose triggers read a dropped view, disable those triggers by
   name and enable them again in the same file. A reconciler rebuilds the stored results.
   The checker lists the triggers.
6. Leave out anything that cannot run in a transaction, such as `CREATE INDEX CONCURRENTLY`. A
   release puts it in `post-commit/NNNN.sql`, which runs after the commit.

[`.devtools/pgsql/check-migrations.php`](../.devtools/pgsql/check-migrations.php) checks
the directory against these rules. It fails when a number means different changes on
different engines, when a number is missing above the baseline, when the claims in
`RESERVATIONS.md` disagree with the files, when a migration above 0322 breaks the rules above,
and when a SQLite file exists above the freeze.
`.devtools/pgsql/run-tests.sh` runs it before the suite.

```sh
php .devtools/pgsql/check-migrations.php
```

## Related reading

- [db/pgsql/README.md](../db/pgsql/README.md): the baseline schema, the initial data seeder,
  and importing a SQLite database.
- [ADR-0004](../docs/adr/0004-engine-specific-migrations.md): engine-specific migration rules.
- [ADR-0008](../docs/adr/0008-postgresql-only-runtime-engine.md): SQLite as an input format.
