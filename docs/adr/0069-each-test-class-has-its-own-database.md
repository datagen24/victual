# ADR-0069: Each PHPUnit test class has its own database, copied from one migrated template

- **Status:** **Accepted 2026-12-29**, by the merge of the pull request that adds this record.
  The maintainer chose on 2026-12-29 to accept it that way instead of in a pull request of its
  own.
- **Decider:** datagen24 (maintainer).
- **Recorded:** 2026-12-29, against `master` at `03514b51`.
- **Referenced by:** [issue 1179](https://github.com/datagen24/victual/issues/1179).
- **Relationship:** partly supersedes accepted [ADR-0025](0025-three-test-tiers.md): only the
  isolation unit in decision 2, a schema for each test class. The rest of decision 2 and every
  other decision there is unchanged. Follows from accepted
  [ADR-0063](0063-a-transactions-principal-is-established-once-through-gated-database-entry-points.md)
  decision 5.

## Context

ADR-0025 decision 2 gives each PHPUnit test class "a throwaway schema", reached by setting
`search_path`. Two later facts make that unit unsuitable.

- ADR-0063 decision 5 has every `SECURITY DEFINER` function set its own `search_path` and name
  each table with its schema. Such a function reads `public.users`. It never sees the `users`
  table of a class that lives in another schema, so a test would exercise it against the wrong
  rows.
- A deployment has one schema, `public`, owned by the migrating role and granted to the
  application by `deploy/postgres/roles.sql`. A schema per class is a layout only the suite has,
  and its privileges have to be made by the suite.

Migrating each schema also costs seconds for every class, because PostgreSQL cannot copy a
schema.

## Decision

1. **Each PHPUnit test class gets a database of its own.** Its tables are in `public`, as in a
   deployment. The class drops the database when it ends.
2. **The database is a copy of one migrated template.** `run-tests.sh` provisions the roles with
   `deploy/postgres/roles.sql`, runs `bin/victual-migrate` once as the migrating role, and each
   class copies the result with `CREATE DATABASE ... TEMPLATE`. A test about migrating starts
   from a provisioned but empty database instead.
3. **The tests connect as the application's login.** A class whose subject is the migrating
   role's work, such as an import, says so and connects as that role. The superuser is
   for setup and cleanup: databases, roles, extensions, and watching other sessions' locks.

A PostgreSQL superuser, a real server and the shared migrations stay as ADR-0025 has them.
Nothing here applies to the pgTAP tier or to the label scripts, which keep their schemas.

## Options considered

- **Keep a schema per class, and a second harness for the classes that reach a definer
  function.** Two harnesses to maintain, and a class moves between them when the code it tests
  changes.
- **Write the definer functions without schema names.** ADR-0063 decision 5 rules it out: the
  caller could then choose which table the function reads.

## Consequences

- A definer function and the test that calls it see the same rows.
- A missing grant fails the suite, because the tests no longer run as a superuser.
- A test cannot create a table through the application's connection. It uses the migrating
  role's connection for that.
- Copying a database takes a file copy on the server. The template must have no open connection
  while it is copied.
