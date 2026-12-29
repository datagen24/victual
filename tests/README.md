# Tests

PHPUnit tests that run against a real PostgreSQL database. This directory is tier 1 of the
three test tiers in [ADR-0025](../docs/adr/0025-three-test-tiers.md):

| Tier | Tests | Location |
|---|---|---|
| 1 | PHPUnit against PostgreSQL, for application code | this directory |
| 2 | pgTAP, for SQL functions, triggers, and logic-bearing views | [.devtools/pgtap/](../.devtools/pgtap/README.md) |
| 3 | Playwright probes, for the browser | [.devtools/frontend/](../.devtools/frontend/README.md) |

## Contents

- `bootstrap.php`: PHPUnit's bootstrap. It loads the autoloader and nothing else;
  application configuration is loaded later by
  `Victual\Tests\Support\PgsqlSchemaTestCase::Boot()`.
- `Pgsql/*Test.php`: the test classes.
- `Pgsql/*-helper.php`: scripts a test runs in a separate PHP process. A scenario needs its
  own process when it must define a `VICTUAL_*` constant before `config-dist.php` runs, or
  when it races two connections against each other.
- `Pgsql/snapshots/`: recorded API responses that the `contract` suite compares against.
- `Pgsql/fixtures/`: data files for individual tests.
- `Support/`: shared base classes and test doubles. `PgsqlSchemaTestCase` gives each test
  class its own database, copied from a migrated template, and injects it into
  `DatabaseService` ([ADR-0069](../docs/adr/0069-each-test-class-has-its-own-database.md)).
  `SuiteConnection` opens connections as the suite's three roles.
- `fixtures/consumption-events/` and `fixtures/consumption-refill/`: request-and-response
  scenarios for the consumption APIs. Each directory has its own README:
  [consumption events](fixtures/consumption-events/README.md) and
  [consumption refills](fixtures/consumption-refill/README.md).

## Running the tests

Each `<testsuite>` in [phpunit.xml](../phpunit.xml) is also a phase of
[`.devtools/pgsql/run-tests.sh`](../.devtools/pgsql/run-tests.sh), with the same name.
`run-tests.sh` sets the connection environment; `phpunit.xml` configures no connection.

```sh
.devtools/pgsql/run-tests.sh rbac   # one phase
.devtools/pgsql/run-tests.sh        # every phase ("all")
```

`all` runs one phase per processor at a time, up to four. Set `SUITE_JOBS` to change that; `SUITE_JOBS=1`
runs them one after another. A phase that fails prints its log when it ends, and every log is
in `$SUITE_SCRATCH/phases/`. CI runs each phase in a job of its own and, on a pull request, only the
phases the change can affect ([CI change selection](../.devtools/ci/README.md)).

`run-tests.sh` also runs phases that are not PHPUnit suites: the SQLite-against-PostgreSQL
differential checks, `pgtap`, and `check-migrations.php`. Its header comment lists every
phase and describes what each one checks. [docker-compose.yml](../docker-compose.yml)
defines the services the suite expects.

### Roles

Start `run-tests.sh` with `PGUSER` and `PGPASSWORD` of a superuser. It creates the database
roles of a deployment with
[`deploy/postgres/roles.sql`](../deploy/postgres/roles.sql) and then points the tests at them:

| Role | Environment | Used for |
|---|---|---|
| Application login | `PGUSER`, `PGPASSWORD` | everything the application does, and a test's own connection |
| Migrating role | `SUITE_MIGRATE_USER`, `SUITE_MIGRATE_PASSWORD` | migrations, imports, and tables or triggers a test changes |
| Superuser | `SUITE_ADMIN_USER`, `SUITE_ADMIN_PASSWORD` | creating and dropping databases and roles |

The first two hold no superuser, `CREATEROLE` or server-level right, and the run stops if one
does. `SUITE_ROLE_PREFIX` changes the prefix of their names from `victual_`.

## Adding a test

1. Put the class in `Pgsql/` and extend `Victual\Tests\Support\PgsqlSchemaTestCase`.
2. Register the file in an existing `<testsuite>` in `phpunit.xml`. A new suite also needs a
   matching phase in `run-tests.sh`: a function, a line in its `case`, and a name in `PHASES`.
   Phases run at the same time on one server, so give the phase its own database name and
   scratch directory. Restrict a query on `pg_locks` or `pg_stat_activity` to
   `current_database()`: both views list every database on the server.
3. Use `self::MigratorPdo()` for a statement that changes the schema, such as `DISABLE TRIGGER`.
   Set `RUNS_AS_MIGRATOR` in a class whose subject is a migration or an import.
4. Code that the change adds needs tests that reach it. The coverage floor and ratchet are
   described in [AGENTS.md](../AGENTS.md#ground-rules) and
   [.devtools/coverage/README.md](../.devtools/coverage/README.md).
