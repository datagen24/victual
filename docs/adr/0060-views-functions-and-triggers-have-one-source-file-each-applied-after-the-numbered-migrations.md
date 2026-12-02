# ADR-0060: Views, functions and triggers have one source file each, applied after the numbered migrations

- **Status:** **Proposed.** Nothing here constrains work until the maintainer accepts it in a
  separate pull request. The decisions marked as open questions below need the maintainer's
  answer before acceptance.
- **Decider:** datagen24 (maintainer). Acceptance is its own pull request; see the
  lifecycle rule in [the index](README.md).
- **Recorded:** 2026-12-01, against `master` at `d997942`. Design only: it changes no code,
  reserves no migration number and amends no accepted record.
- **Referenced by:** [issue 1157](https://github.com/datagen24/victual/issues/1157), which
  asks for this record before implementation.
- **Relationship:** [ADR-0059](0059-domain-logic-lives-in-postgresql-and-the-application-host-is-a-thin-layer.md)
  decision 7 makes issue 1157 a gate on every migration unit of tracking
  [issue 1173](https://github.com/datagen24/victual/issues/1173): new or changed views,
  functions and triggers follow "the accepted source-file model". This record proposes that
  model. Decision 6 below applies ADR-0059 decision 3c requirement 5 to objects this record
  recreates. The mechanism for the trusted actor context and its owner roles stays with
  [issue 1179](https://github.com/datagen24/victual/issues/1179).
- **Changes the model of:** [ADR-0002](0002-squashed-baseline.md) and
  [ADR-0004](0004-engine-specific-migrations.md). Neither decision is reversed. ADR-0002's
  baseline still stands in for migrations 0001–0255, and ADR-0004's engine rules still govern
  the numbered files. Decision 1 freezes the baseline's object files as history, and the
  section "Effect on ADR-0002 and ADR-0004" states each change.

## Context

### The problem

The current definition of a view, function or trigger is in whichever numbered migration last
replaced it. Reading `stock_current` means finding its latest redefinition. Reviewing a change
to it means reading a full copy of its body. A change to a view's output columns is a drop and
recreate of every view layered on it, and the migration restates each of those views as well.
Issue 1157 describes the effects in full. ADR-0059 moves more logic into these objects, so the
cost grows with each unit of issue 1173.

### How the runner works at `d997942`

`DatabaseMigrationService::MigrateDatabase()` holds a session advisory lock
(`PostgresDialect::WithMigrationLock()`) for the whole run. Inside it, `RunMigrations()` does
the following, in this order:

1. Creates the `migrations` table when it is missing.
2. On an empty database, loads every file in `db/pgsql/baseline/` in name order, seeds
   initial data (ADR-0003), records migrations 1–255, and commits. This is one transaction.
3. Runs every migration file this engine has, in number order. A recorded number is skipped,
   except `8888` and `9999`, which run every time and are never recorded. Each SQL migration
   commits in its own transaction (`ExecuteSqlMigrationWhenNeeded()`), and each PHP migration
   in its own `DatabaseService::InTransaction()` call.
4. Syncs user setting defaults and flags a generated administrator password.

There is no single transaction across migrations. A failure at migration *k* leaves the
migrations before *k* committed.

The request-time check (`SchemaVersionMiddleware`) compares the set of recorded migration
numbers with the set this image has files for. It answers 503 when the database is missing a
migration, or has one this image does not know. The second case is an image rollback. The
operator manual's rollback section records the behaviour on kind on 2026-10-08: the older
`migrate` initContainer exited 0 without changing anything, and the older pod never became
ready.

The chart runs `bin/victual-migrate` as an initContainer of every application pod
(`deploy/helm/victual/templates/victual.yaml`), so the runner runs on every pod start.

### Measurements

Measured 2026-12-01 against `d997942`, in this session's container: PostgreSQL 16.15, PHP
8.3.6. The tree requires PHP 8.4's `PDO\Pgsql`, so `bin/victual-migrate` ran with an
`auto_prepend_file` that declares `PDO\Pgsql` as a subclass of `PDO`; the shim changes no SQL.
The database was empty apart from the seed. PostgreSQL 15 was not measured.

**Definitions in the files.** Counted over the migrations numbered 0266–0320. A plain search
for `CREATE [OR REPLACE] VIEW|FUNCTION <name>` in `migrations/*.pgsql.sql` gives issue 1157's
figures (40 view definitions of 26 names, 70 function definitions of 59 names), because it
also counts matches inside `--` comments. Counting statements only, with comments removed:

| Source | Views | Functions | Triggers |
|---|---|---|---|
| `migrations/0266`–`0320` `.pgsql.sql` | 30 definitions, 20 names | 69 definitions, 59 names | 21 definitions, 19 names |
| `migrations/0283.pgsql.php` | 0 | 5 | 5 |
| `db/pgsql/roles-schema.sql`, loaded by `0266.pgsql.php` | 2 | 0 | 0 |
| `db/pgsql/baseline/` (13 files, 206,836 bytes) | 45 | 59 | 55 |

The most redefined objects match the issue: `stock_current` 4 times, `stock_splits` 3,
`trg_cascade_product_removal` and `trg_cascade_change_qu_id_stock` 3 each. Definitions also
live outside `.sql` migrations, so a tool that reads only `migrations/*.sql` misses some.

**Objects in a migrated database.** A fresh database migrated to 0320 (6.46 s wall clock) holds
the following in schema `public`, read from the catalog:

- 89 tables, 50 views, 108 functions (89 PL/pgSQL, 19 SQL) and 76 triggers.
- 3 of the triggers are `INSTEAD OF` triggers on the view `stock_next_use`. Dropping that view
  drops them.
- The longest chain of views built on views is 6 deep, with 44 view-to-view edges.
  `stock_current` has 8 transitive dependent views and `stock_edited_entries` 5.
- 5 views call a function from `public`.
- 16 functions name a view in their body, found by a word match on `prosrc`. PostgreSQL
  records no dependency for these, because PL/pgSQL and string-bodied SQL functions are
  resolved when they run.
- One function, `label_current_import_epoch()`, is used by 6 column defaults.
- No function is `SECURITY DEFINER`, and no function has an explicit ACL: all 108 are
  executable by `PUBLIC`, PostgreSQL's default.
- No function name is overloaded, no trigger function serves two triggers, and no function has
  a `BEGIN ATOMIC` body or takes or returns a view's row type.

**Cost of applying every object.** Every function, view and trigger definition was extracted
from the catalog (`pg_get_functiondef`, `pg_get_viewdef`, `pg_get_triggerdef`) and reapplied in
one transaction, with `check_function_bodies` off, functions first, views in dependency order,
then triggers. Five runs took 145–194 ms. A variant that drops every view and recreates it took
157–166 ms. A `pg_dump --schema-only` taken before and after ten such runs was identical once
`--` comment lines and the per-run `\restrict` and `\unrestrict` lines were removed.

**Cost of checking without applying.** Hashing the 235 extracted definition files with SHA-256
in PHP took 2.3 ms. Hashing the catalog's own rendering of every function, view and trigger in
one query took 3.2–3.8 ms.

**Locks.** With a second session holding a transaction that had read `stock_current`,
`CREATE OR REPLACE VIEW stock_current` waited for its lock and was cancelled at a 1 s
`lock_timeout`. PostgreSQL takes `ACCESS EXCLUSIVE` on a view it replaces, and
`CREATE TRIGGER` takes `SHARE ROW EXCLUSIVE` on the table. A waiting lock request also blocks
every later reader of that view.

**Incompatible view change.** `CREATE OR REPLACE VIEW` that drops a column or changes a column's
type fails with SQLSTATE `42P16`.

The extraction, timing and comparison were done with throwaway scripts against a local
cluster. Repeating them needs a database migrated from this tree, the three catalog functions
above and `pg_depend` for the order.

## Decision (proposed)

### Decision 1: Layout

Each managed object has one file under `db/pgsql/schema/`:

| Directory | One file per | Holds |
|---|---|---|
| `functions/<name>.sql` | function, trigger functions included | `CREATE OR REPLACE FUNCTION`, its settings, comment, owner and grants |
| `views/<name>.sql` | view | `CREATE OR REPLACE VIEW`, its comment and grants |
| `triggers/<table>/<trigger>.sql` | trigger | `CREATE OR REPLACE TRIGGER` and its comment |
| `reconcilers/<name>.sql` | derived-state rebuild (decision 5) | one statement list, no `COMMIT` |

`<name>` is the object name as PostgreSQL stores it, which is lower case for unquoted
identifiers: `trg_stock_log_UPD` is `trg_stock_log_upd.sql`. Trigger names are unique per
table only, so the table is part of the path. A managed function name is not overloaded; the
checker refuses a second function of the same name.

Everything that describes a managed object is in its file. `CREATE OR REPLACE FUNCTION` sets
every property the statement omits back to its default. For example, `0302` sets
`jit = off` on `rebuild_stock_log_cache_for_product()` with a separate `ALTER FUNCTION`. In the
new layout that setting is a `SET jit = off` clause in the function's own file, or the next
reapply removes it. A numbered migration never `ALTER`s a managed object.

**A function that table state uses stays a managed file, and the pass never drops it.** A
function used by a column default, a check constraint, an index expression or a generated
column is *table-bound*. `label_current_import_epoch()` is the one case at `d997942`. Its file
is replaced like any other. A change to its signature is a numbered migration, because the
table definitions refer to it.

**The baseline's object files are frozen, not dissolved.** `db/pgsql/baseline/03_*` to `06_*`
stay as they are, with a header saying they are history. A fresh install still replays
migrations 0256 up to the cut-over (decision 9) over the baseline, and those migrations replace,
alter and drop baseline objects. Moving the baseline's objects into `schema/` would break that
replay.

Dissolving them needs a new baseline squashed at the cut-over. It would carry the rows that
migrations 0266, 0281, 0283, 0308 and 0320 seed, so it needs ADR-0003's seed rule revisited.
That is a later record that would supersede part of ADR-0002. After the cut-over, the only *current* definition of each object is its `schema/` file. The baseline and migrations up
to the cut-over hold earlier versions, in the same way migrations 0001–0255 do.

### Decision 2: Dependency order

The pass applies objects in this order:

1. Functions, in name order, with `SET LOCAL check_function_bodies = off`. `pg_dump` restores
   functions the same way. With bodies unchecked, a function can name a view that the pass
   creates later. The rules in decision 1 keep functions free of creation-time dependencies on
   views: no `BEGIN ATOMIC` bodies, and no argument or return type that is a view's row type.
2. Views, in an order derived from declared dependencies.
3. Triggers, after the tables and views they attach to.
4. Reconcilers (decision 5).

**Each view file declares the managed views and functions it reads** in a header line,
`-- @depends: stock_current, victual_user_setting`. The runner sorts views topologically by
these headers, and refuses a cycle. CI builds a database and compares the headers with
`pg_depend`: every view-to-view and view-to-function edge in the catalog is declared, and every
declared edge exists. A missing or stale header fails the build. It never misorders a
deployment silently.

A single manifest file was not chosen: every change to any view would edit the same file, and
two branches would conflict there for the reason they conflict in `RESERVATIONS.md` today.
Parsing SQL to find references was not chosen: the tree has no SQL parser. A word match also
finds names in comments and string literals, and the 16 function bodies that name views show
how often such matches occur. Applying in any order and retrying failures was not chosen: an
error caused by order would look like an error in the definition.

**A changed output column recreates the dependent views.** The pass replaces a changed view with
`CREATE OR REPLACE VIEW` inside a savepoint. When that fails with SQLSTATE `42P16`, it rolls back
to the savepoint and does the following, in this order:

1. Reads the view's transitive dependent views from `pg_depend`.
2. Drops the view and those dependents without `CASCADE`, dependents first.
3. Recreates all of them from their files in dependency order.
4. Recreates every trigger attached to a recreated view.

When a dependent is not a managed object, the drop fails, and the pass reports the unmanaged
object by name. No `CASCADE` removes it silently. The SQLSTATE identifies the case; the message
text is never read, as ADR-0059 decision 2 requires of the host.

### Decision 3: When to reapply

A table `schema_objects` records one row per managed object:

| Column | Meaning |
|---|---|
| `kind`, `name` | The object, and the primary key |
| `source_sha256` | SHA-256 of the file as applied, after role names are substituted (decision 6), together with the runner's format version |
| `catalog_sha256` | Hash of the catalog's rendering of the object right after it was applied |
| `applied_at`, `applied_by_version` | When, and by which image version (`version.json`) |

The pass reapplies an object when its source hash differs, when the object is missing from the
catalog, or when the catalog hash differs from the recorded one. The last case is a change made
outside the runner, for example in `psql`. The pass reverts it and logs the object's name.
Objects that need nothing are not touched and take no lock.

Applying every object on every run was not chosen. Its time is small: 145–194 ms in the
measurements above. Its locks are the problem. Every pod start would take `ACCESS EXCLUSIVE` on
all 50 views while other pods are serving, and wait behind any open reader, as the lock
measurement shows. A run with nothing to apply costs about 6 ms of hashing and one query.

Plan [10](../plans/landed/10-cold-start-statelessness.md) states no numeric cold-start budget.
The chart gives the application container a startup probe of 30 tries at 2 s, and gives the
`migrate` initContainer no limit. This record therefore states the measured cost and adds no
budget of its own.

### Decision 4: Transaction and lock

The run keeps `WithMigrationLock()` around everything, as it does now. That lock is session
state, so it runs on an infrastructure connection, which ADR-0059 decision 8 permits.

The baseline load stays its own transaction, committed before anything else. The administrator
password is reported only after that commit, as now.

**Everything after the baseline load runs in one transaction**: the pending numbered
migrations, the view drop of decision 5, the pass, the reconcilers, and the always-run
migrations `8888` and `9999`. If any step fails, the database keeps the previous release's
tables, data and definitions, and pods of the previous release keep serving. Today a failure at
migration *k* leaves the migrations before *k* committed. Running `8888` and `9999` after the
pass means they see the current definitions.

Old pods still running during the transaction wait on the locks it holds. The request-time
check would refuse those pods anyway once the new migrations commit. No migration up to 0320
uses a statement that cannot run inside a transaction (`CREATE INDEX CONCURRENTLY`, `VACUUM`).
The checker refuses one above the cut-over. The optimize statement and the generated-id resync
stay outside the transaction, after it, as now.

Keeping today's commit per migration, with the pass as one more transaction, is the
alternative. It changes less code. A failed pass then leaves new tables committed under old or
missing definitions, and the request-time check has to catch that state. Open question 1 asks
the maintainer to choose.

### Decision 5: Numbered migrations do not depend on managed objects

A numbered migration above the cut-over reads and writes tables only. It does not read a managed
view, call a managed function, or rely on the side effect of a managed trigger. When it needs
logic a managed object holds, it inlines the SQL it needs, for example as a common table
expression or as a function in `pg_temp` that it creates and drops itself.

This rule makes the result of a numbered migration the same on every upgrade path. A managed
object's definition at the moment a numbered migration runs depends on which release the
database started from. A fresh install, an upgrade from 0288 and an upgrade from 0310 would
otherwise run the same data migration under different definitions. Under the rule, a numbered
migration sees the same tables on every path, because tables change only in numbered
migrations.

**Views are dropped before the new numbered migrations run.** When a run has a pending numbered
migration above the cut-over, the runner drops every managed view after the last migration up to
the cut-over has run and before the first migration above it. The views are dropped in reverse
dependency order, without `CASCADE`, and the pass recreates them. Two things follow:

- A numbered migration can alter or drop a column that a view reads without restating the view.
  Issue 1157 describes that restatement, and migration 0275 as a case of it.
- A numbered migration that reads a view fails on every path, fresh install included, so CI
  finds it.

Functions and triggers are not dropped, because tables and other triggers need them. The checker
refuses a numbered migration above the cut-over that names a managed function or view, counting
statements only, not comments.

**A migration that writes a table with managed triggers decides what those triggers do.** 16
functions name a view in their body, and some are trigger functions. For example,
`trg_stock_log_INS` refreshes the price caches from `products_average_price`. While views are
dropped, such a trigger fails, so a data migration writing `stock_log` fails loudly. The
migration disables the triggers it does not want, by name
(`ALTER TABLE ... DISABLE TRIGGER <name>`), re-enables them in the same file, and leaves derived
state to a reconciler. A trigger that guards an invariant and does not read a view keeps firing,
and a migration that disables one says why in a comment.

**Derived state is rebuilt by reconcilers after the pass.** A reconciler is a file in
`schema/reconcilers/` that rebuilds stored state computed from managed objects. Examples are
the two price caches and the unit conversion cache. It declares its dependencies with
`@depends`, like a view. It runs after the pass, in the same transaction, when any object in its
dependency closure was applied in this run.

The cache rebuild in migration 0316 (`DELETE`, then
`INSERT ... SELECT` from the views) has this shape, as does `DatabaseImporter::RebuildPriceCaches()`.
Under this rule, state derived from a definition is always rebuilt under the current definition.
It is never rebuilt under a definition from the past.

**Migration 0292 on an old upgrade path.** An upgrade from a database before 0292, such as the
`v0.2.0-MVP` rehearsal fixture at 0288, runs 0292's `reconcile_stock_log_cache()` under the
`stock_edited_entries` of migration 0267. That definition is quadratic in the ledger until 0302.
The consequences are as follows:

- The result is not wrong. Migration 0316 deletes both price caches and refills them from the
  views, and on every path that runs 0292, 0316 runs after 0302's linear definition. 0292's
  rebuilt rows are replaced.
- The cost remains. 0302's header measured one product's rebuild under the old definition at
  1.05 s with 2,907 ledger rows and 40 s with 19,416 rows. The reconcile repeats that once per
  product with ledger rows. At 80 products and a constant per-product cost, that is about 53
  minutes at the larger size. This is arithmetic from those figures; the reconcile was not
  timed.
- Migrations up to the cut-over are history and this record leaves them unchanged. The rule
  above applies to migrations after the cut-over.

Whether to edit 0292 in place to remove the reconcile call is open question 5. The edit would
change no database that has already run 0292, and 0316 would still rebuild the caches on every
other path.

### Decision 6: Ownership and privileges

**Until issue 1179's mechanism is accepted**, the pass keeps today's model. `victual_migrate`
creates and owns every managed object. `deploy/postgres/roles.sql` grants `victual_app` read and
write on tables and views through default privileges. Functions keep PostgreSQL's default
`EXECUTE` for `PUBLIC`, which all 108 functions have at `d997942`.

**Privileges are part of the object's file.** A file states any owner, `REVOKE` and `GRANT` that
differ from the defaults `roles.sql` configures. The pass runs those statements every time it
applies the file. `CREATE OR REPLACE` keeps an object's owner and privileges. A drop and
recreate, under decision 2 or decision 5, resets them to the defaults. The file's statements then
restore them in the same transaction.

**Role names are placeholders.** ADR-0059 decision 3c requirement 8 makes every role name
configurable, so a file names roles by placeholder, such as `{{role:stock_owner}}`. The runner
substitutes the configured name, quoted as an identifier, before applying the file. The source
hash covers the substituted text, so renaming a role reapplies the files that name it.

**`SECURITY DEFINER` functions meet ADR-0059 decision 3c requirement 5** as follows:

| Requirement | How the pass meets it |
|---|---|
| Owned by a dedicated, non-login, least-privilege role, with separate owner roles by domain | The file names its owner role. The pass creates or replaces the function as that role (`SET LOCAL ROLE`), so `victual_migrate` needs `SET` membership in each owner role, granted by the operator in `roles.sql`. Application login roles get no such membership. |
| Explicit `search_path`, `pg_temp` last, every other schema trusted | The function's own `SET search_path` clause, which the checker requires on every `SECURITY DEFINER` file. Schema `public` is owned by `victual_migrate`, and no application role holds `CREATE` on it (`roles.sql`). |
| `EXECUTE` revoked from `PUBLIC` in the transaction that creates the function | The file's `REVOKE` runs in the pass's transaction. PostgreSQL does not show uncommitted catalog changes to other sessions, so no application connection can see the function before the `REVOKE`. |
| Default privileges revoke `PUBLIC` `EXECUTE` for every role that creates functions, including after a drop and recreate | `roles.sql` gains a global `ALTER DEFAULT PRIVILEGES FOR ROLE ... REVOKE EXECUTE ON FUNCTIONS FROM PUBLIC` for `victual_migrate` and each owner role. Per-schema default privileges cannot remove a global grant, so it is global. Each owner role is listed because, under `SET LOCAL ROLE`, the owner role is the creating role. |
| `EXECUTE` granted only to the roles that need it | The file's `GRANT`s. |
| pgTAP tests, including after a function is dropped and recreated | The pass's drop path (decisions 2 and 5) is exercised in the tests, with the requirement 6 privilege tests run afterwards. |

Whether the owner role needs `CREATE` on the schema to create or replace a function differs from
operation to operation, and PostgreSQL 15 and 16 differ in role-membership rules. Acceptance
prerequisite 2 establishes this on both versions. Where the owner role needs `CREATE`, the pass,
running as the schema owner `victual_migrate`, grants it and revokes it inside the same
transaction, so the owner role holds no `CREATE` in any committed state.

Revoking `PUBLIC` `EXECUTE` from every function is not part of this record. A view checks
`EXECUTE` on the functions it calls as the user who reads the view, so `victual_app` needs
explicit grants first. Issue 1179 and the units of issue 1182 decide that change.

### Decision 7: Rollback

A release is a schema state, as ADR-0059's consequences say. Rolling an image back does not roll
the database back.

**An older image never applies its files over a database that a newer numbered migration
changed.** When the database records a numbered migration this image has no file for, the runner
skips the pass and every other step and exits 0, as the older `migrate` initContainer does today.
The request-time check then keeps the older pod unready. The reason is that the older files can
read a column a newer migration dropped, or omit a column newer code reads. Applying them would
fail, or would break the newer pods that are still serving.

**Rolling logic back needs the operator's explicit request.** When the numbered migrations
match, a release changed only managed objects. Applying the older files is then possible, because
the tables are the ones both releases expect. By default the runner refuses to apply files when
`schema_objects` records a newer `applied_by_version` than its own image. The refusal leaves the
older pod unready, as for a numbered rollback. An operator who wants the older logic sets a
`--allow-object-downgrade` flag on that `migrate` run. Without the default refusal, pods of two
versions restarting during a rolling update would each reapply their own files, alternately.

A logic rollback restores definitions, not data. Rows that triggers or functions wrote under
the newer definitions stay. Reconcilers whose dependencies changed run again, so caches match
the older definitions.

**The request-time check compares the managed set too.** `SchemaVersionMiddleware` compares a
digest of `schema_objects` with the digest of this image's files. It answers 503 on a mismatch,
with the same wording rules as a migration mismatch. The image computes its own digest once,
at build time or once per process, never per request. The database side is one query, which can
share the round trip with the migration-number query.

### Decision 8: Tooling

- **`.devtools/pgsql/check-migrations.php`** refuses, above the cut-over:
  - a numbered migration that creates or replaces a view, function or trigger with a managed
    name;
  - a numbered migration that names a managed view or function in a statement (decision 5);
  - a statement that cannot run in a transaction (decision 4).

  `DROP` of a table-bound function and `ALTER TABLE ... DISABLE TRIGGER` stay allowed.
- **A new checker for `db/pgsql/schema/`** refuses:
  - a file whose name does not match the one object it defines;
  - a second definition of a name, or an overloaded function name;
  - an `@depends` cycle;
  - a `SECURITY DEFINER` function without `SET search_path` ending in `pg_temp`;
  - a role name not written as a placeholder.

  CI compares the `@depends` headers with `pg_depend` on a built database.
- **The pgTAP completeness list** (`.devtools/pgtap/README.md`, `check-pgtap-coverage.php`) reads
  function and trigger names from `db/pgsql/schema/` instead of from `migrations/`. The list
  stays keyed by object name, so existing rows keep their meaning. It reads `migrations/*.php`
  and the files they load only up to the cut-over, which today's checker does not do.
- **`migrations/RESERVATIONS.md`** states that a number is claimed only for a table, column,
  index, constraint, data or table-bound change. A change to a managed object alone needs no
  number.
- **`db/pgsql/README.md`**, **`migrations/README.md`** and the operator manual's
  [updating and migrations](../manual/operator/updating-migrations.md) chapter describe the
  layout, the pass, the rules of decision 5 and the rollback rules of decision 7.
- **A schema comparison in CI** builds two databases: a fresh install, and an upgrade from the
  oldest release the upgrade rehearsal covers (`v0.2.0-MVP`, at migration 0288). It compares
  their `pg_dump --schema-only` after removing `--` comment lines and the `\restrict` and
  `\unrestrict` lines, which differ on every run of `pg_dump` 16.10 or later. The measurement
  above found no other difference after ten full passes.
- **`.devtools/pgsql/schemagatetest.php`** covers the digest mismatch, the refused downgrade and
  the explicit downgrade.

### Decision 9: The cut-over

One implementation unit moves the tree to this model. It does the following:

1. Adds a numbered migration that creates `schema_objects`. Its number is the cut-over,
   `DatabaseMigrationService::SCHEMA_OBJECTS_CUTOVER_MIGRATION_ID`. Like
   `SQLITE_FROZEN_MIGRATION_ID`, it is a fixed constant, not computed from the tree.
2. Writes one file per object present after that migration. The text comes from the source that
   last defined the object, with its comments, and must match the catalog's rendering of an
   unchanged build.
3. Makes the runner apply everything on the first run after the cut-over, because
   `schema_objects` is empty. That costs about 150 ms by the measurement above.

After the cut-over, the pass refuses to finish when schema `public` holds a view, function or
trigger that is neither a managed object nor owned by an extension. Such an object is either a
file deleted without the matching change, or a change made outside the runner.

**Removing a managed object deletes its file, and the pass drops it.** `schema_objects` records
what the pass manages, so a recorded object with no file is dropped at the start of the pass:
triggers first, then views, then functions. A table-bound function is the exception, because a
numbered migration drops it.

Issue 1157's sketch leaves drops to numbered migrations. With views dropped before numbered migrations (decision 5), a numbered drop of a view would have
nothing to drop, and a numbered drop of a function would run before the pass has removed the
objects that use it. Open question 3 asks the maintainer to confirm this change.

### Effect on ADR-0002 and ADR-0004

- ADR-0002's decision stands: an empty PostgreSQL database loads the baseline, records 1–255
  and continues from 0256. After the numbered migrations, a second step, the pass, runs. The
  baseline's object files become frozen history (decision 1). `migratedifftest.php` keeps
  comparing tables. The pass changes no table, only the definitions on the PostgreSQL side.
- ADR-0004's rules govern numbered files and are unchanged. Above 0265 every migration is
  PostgreSQL-only, and so is every file in `db/pgsql/schema/`. `schema_objects` is per engine,
  like `migrations`: `trigdifftest.php` has to exclude it from its table comparison, and
  `DatabaseImporter` must not copy it. The importer's target database is built by
  `MigrateDatabase()`, which fills the table.
- Nothing compares one engine's migration numbers with the other's, as ADR-0004 requires. The
  managed-set digest is PostgreSQL-only.

## Options considered

- **Keep every definition in numbered migrations.** Rejected. It keeps the problem issue 1157
  describes, and ADR-0059 makes it larger.
- **Apply every object on every run.** Rejected (decision 3): it locks all 50 views on every
  pod start.
- **A single dependency manifest.** Rejected (decision 2): one file that every change edits.
- **Derive dependencies by parsing SQL, or by retrying failures.** Rejected (decision 2).
- **Dissolve the baseline's object files at the cut-over.** Deferred (decision 1): it needs a
  new squashed baseline and ADR-0003's seed rule revisited.
- **Leave data migrations free to read managed objects, and document which definition they
  saw.** Rejected (decision 5). The definition seen would depend on the database's starting
  release, and 0292 shows the cost on one path.
- **Disable all triggers during numbered migrations with `session_replication_role = replica`.**
  Rejected. It also disables the foreign-key triggers, so referential integrity would go
  unchecked during data migrations.
- **Let any image apply its own files unconditionally.** Rejected (decision 7). Pods of two
  versions would overwrite each other's definitions during a rolling update.
- **Flyway or Sqitch as the runner.** Not chosen. Issue 1157 names their repeatable-migration
  and rework patterns as the model. Adopting either tool would replace `DatabaseMigrationService`,
  its request-time check and ADR-0004's engine rules. It would also add a dependency to the
  `migrate` image. The pass needs about the same code as the checks already in the tree.

## Consequences

- **A change to one view is a diff of one file**, and `git log` and `git blame` on that file
  show its history from the cut-over on. Earlier history stays in the baseline and the
  migrations up to the cut-over.
- **A logic change needs no migration number.** Two branches that change the same view conflict
  in that view's file, at the changed lines. Branches that change different objects do not
  conflict.
- **Numbered migrations get stricter.** They cannot use managed objects, and a migration that
  writes a table with view-reading triggers has to disable them and leave the rebuild to a
  reconciler. That is more work per data migration than today, in exchange for a result that is
  the same on every upgrade path.
- **A release is one transaction** under decision 4. A release with a long data migration holds
  its locks until the end, and old pods wait on them instead of failing.
- **Out-of-band changes are reverted.** An operator's `psql` fix to a managed function lasts
  until the next pod start. The pass logs each reverted object by name. A fix that has to stay
  is a change to the file.
- **Rollback becomes possible for logic-only releases**, behind an explicit flag. It is still not
  possible past a numbered migration, as now.
- **The tooling grows.** There are two checkers, a schema comparison job, a pgTAP source change
  and the `@depends` check. Their cost is in CI time and in rules a contributor has to learn.
- **Two copies of history remain.** The baseline and migrations up to the cut-over hold earlier
  definitions of managed objects until a later record squashes a new baseline. Anyone reading
  `db/pgsql/baseline/` for current behaviour reads the wrong file; the files' headers say so.

## Acceptance prerequisites

1. The maintainer answers open questions 1 to 6.
2. A spike on PostgreSQL 15 and 16 shows the pass creating, replacing, and dropping and
   recreating a `SECURITY DEFINER` function owned by a non-login `NOINHERIT` role, running as
   `victual_migrate`. The spike records which privileges the owner role needs for each
   operation. In no committed state does the owner role hold `CREATE` on the schema, and in no
   committed state can `PUBLIC` execute the function. Draft pgTAP tests for ADR-0059 decision
   3c requirement 6's privilege checks pass on both versions.
3. If open question 1 is answered with one transaction: the upgrade rehearsal
   (`.devtools/pgsql/upgrade-rehearsal/rehearse.sh`) from `v0.2.0-MVP` passes with every pending
   numbered migration in one transaction, and the record names the run.

## Open questions

These are maintainer decisions. The record states a recommendation for each.

1. **One transaction per release, or a commit per migration?** Recommended: one transaction from
   the first pending numbered migration to the end of the pass (decision 4). The alternative
   keeps today's commit per migration and adds the pass as one more transaction.
2. **Drop all managed views before the numbered migrations above the cut-over?** Recommended:
   yes (decision 5). It lets migrations change columns without restating views, and it makes a
   migration that reads a view fail on every path. The cost is that data migrations writing
   tables with view-reading triggers must disable those triggers. The alternative relies on the
   static check alone.
3. **Does the pass drop objects whose file was deleted?** Recommended: yes, except table-bound
   functions (decision 9). Issue 1157's sketch keeps drops in numbered migrations.
4. **Refuse an older image's files by default?** Recommended: yes, with
   `--allow-object-downgrade` to override (decision 7). The comparison key is `version.json`. How
   pre-release and hotfix suffixes such as `0.2.0-MVP` and `0.4.1-hotfix1` order needs a rule.
   The implementation states that rule, and it needs the maintainer's agreement.
5. **Edit migration 0292 in place to drop its reconcile call?** Recommended: no, unless an
   upgrade rehearsal at a realistic ledger size shows the upgrade time from before 0292 is too
   long. The edit is safe for correctness, because 0316 rebuilds both caches on every path that
   runs 0292. It is still an edit to a landed migration, which `RESERVATIONS.md` does not
   address.
6. **Revert out-of-band changes, or refuse to start?** Recommended: revert and log (decision 3).
   Refusing would make an operator's emergency fix block every later pod start until someone
   reconciles it by hand.
