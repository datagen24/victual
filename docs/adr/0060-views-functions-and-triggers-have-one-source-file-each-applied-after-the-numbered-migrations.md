# ADR-0060: Views, functions and triggers have one source file each, applied after the numbered migrations

- **Status:** **Accepted 2026-12-28.** Accepted as merged at `876c65d`, with all three
  acceptance prerequisites met; the accepting pull request records the evidence. Issue 1157
  implements it, and its implementation does not merge until prerequisite 3's merge gate passes.
  The maintainer answered open questions 1 to 6 on 2026-12-02. The decisions below carry the
  answers, and "Answered questions" records each one.
- **Superseded in part:** [ADR-0072](0072-managed-constraint-triggers-can-defer-product-defaults.md)
  supersedes the trigger file format in decision 1 only where a managed trigger needs deferral.
- **Superseded in part:** [ADR-0071](0071-the-mqtt-state-publisher-uses-a-dedicated-database-login.md)
  gives the state publisher's login named function grants instead of decision 6's default grant
  for later login roles that read views.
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
| `applied_by_revision`, `applied_by_commit_time` | The source revision and commit time of the image that applied it (decision 7) |

The pass reapplies an object when its source hash differs, when the object is missing from the
catalog, or when the catalog hash differs from the recorded one. The last case is a change made
outside the runner, for example in `psql`. Objects that need nothing are not touched and take no
lock.

**The catalog hash covers everything that defines the object's behaviour and access.** That is
the catalog's rendering (`pg_get_functiondef`, `pg_get_viewdef`, `pg_get_triggerdef`), which for a
function includes `SECURITY DEFINER` and its `SET search_path`, plus the object's owner and its
ACL in sorted order. The renderings omit owner and ACL, so without them a `GRANT EXECUTE ... TO
PUBLIC` or an `ALTER ... OWNER TO` made out of band would go undetected, and those are the
properties ADR-0059 decision 3c requirements 5 and 6 make security boundaries.

**An out-of-band change is reverted, recorded and surfaced** (answered question 6):

- The pass reverts the object to its file, including owner and ACL.
- It writes a row to `schema_drift`: the object, the recorded and found catalog hashes, what it
  reverted, and when. The health and diagnostics output lists recent drift. An administrator
  indicator may show it too.
- Drift on a `SECURITY DEFINER` function, or on any managed object's owner or ACL, is also
  logged as a security event under ADR-0006.

**An operator can hold an emergency fix by pinning the object.**
`bin/victual-migrate --pin <kind>:<name> --reason "<text>"` records the object's current catalog
hash, the reason and who set it in `schema_pins`. Only the migration role can write that table.

- The pass leaves a pinned object alone while its catalog hash still matches the pin.
- The pin clears when a release changes the object's source file, which is normally the release
  that ships the fix. `--unpin` clears it by hand.
- The health and diagnostics output lists every pinned object, so a pin is not forgotten.
- A pin cannot exempt an object from ADR-0059 decision 3c requirement 5. Pinning a
  `SECURITY DEFINER` function that `PUBLIC` can execute, or one without a trusted
  `search_path`, is refused.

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

**A release is never observed partly applied** (answered question 1). Where the server's limits
allow it, everything after the baseline load commits as one transaction. Where they do not, the
release commits in guarded batches that no client can observe in between. Both modes run on a
PostgreSQL server Victual does not administer (ADR-0059 decision 5).

**The runner checks its budget first.** It estimates the release's lock footprint: the pending
numbered migrations, the views decision 5 drops, and the objects the pass will apply with their
dependents. It compares that estimate with the server's lock table, sized by
`max_locks_per_transaction` × `max_connections`. Any role can read both with `SHOW`, so the check
needs no superuser and no server-level setting. The comparison keeps a safety margin, because
the lock table is shared with every other session on the server, which matters on a shared
server. The runner logs the mode it chose and why.

**Within budget, the release is one transaction.** It covers the pending numbered migrations,
the view drop of decision 5, the pass, the reconcilers, and the always-run migrations `8888` and
`9999`. If any step fails, the database keeps the previous release's tables, data and
definitions, and pods of the previous release keep serving. Running `8888` and `9999` after the
pass means they see the current definitions. Because decision 3 applies only changed objects and
decision 5 drops only affected views, a typical release stays well within budget.

**Over budget, the release commits in guarded batches.** This is expected on the cut-over, on a
jump across several releases, and on a large upgrade:

1. The runner first commits a row in `schema_release` saying that release *N* is in progress.
2. While that row is present, `SchemaVersionMiddleware` answers 503, as it does for a missing
   migration. No pod serves the partly applied state.
3. Each batch commits a group of numbered migrations together with the reapplication of the
   managed objects they affect, so every committed point is internally consistent.
4. The runner is idempotent. After a failure, the next run resumes from the last committed batch.
5. The last batch clears the in-progress row in the same transaction.

In batched mode a failure cannot roll back to the previous release. Recovery is forward only:
fix the cause and run again. The database is still never served in a mixed state. The operator
manual states this, and decision 7 covers its effect on rollback.

Old pods still running during a transaction wait on the locks it holds. The request-time check
would refuse those pods anyway once the new migrations commit.

**A statement that cannot run in a transaction runs from the post-commit step list.** No
migration up to 0320 uses one (`CREATE INDEX CONCURRENTLY`, `VACUUM`). If a later release needs
one, it is declared as a post-commit step, which runs after the release commits, beside the
optimize statement and the generated-id resync that already run there. The checker refuses such
a statement anywhere else above the cut-over.

Keeping today's commit per migration, with the pass as one more transaction, was not chosen: a
failure would leave new tables committed under old or missing definitions, observable by clients
until the request-time check caught it.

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

**The views a numbered migration affects are dropped before it runs** (answered question 2).

- Each numbered migration above the cut-over declares the tables it changes in a header line,
  `-- @alters stock, stock_log`.
- Before the pending numbered migrations run, the runner drops the managed views that depend,
  directly or transitively, on any declared table. It finds them through `pg_depend`. They are
  dropped in reverse dependency order, without `CASCADE`, and the pass recreates exactly those
  views.
- A migration that declares `@alters *`, and the cut-over itself, drop every managed view.
- CI checks each declaration: it diffs the catalog before and after the migration, and fails when
  a changed table is not declared. The header therefore cannot drift from what the migration
  does.

Three things follow:

- A numbered migration can alter or drop a column that a view reads without restating the view.
  Issue 1157 describes that restatement, and migration 0275 as a case of it.
- A numbered migration that reads a dropped view fails on every path, fresh install included,
  so CI finds it. The static check below covers views the migration does not declare.
- A typical release drops only the views on the tables it changes. Old pods block only on reads
  of those views, and the release stays within decision 4's budget for one transaction.

Dropping every managed view before every release with a migration was not chosen. It would lock
all 50 views for the length of the release and put every such release outside the one-transaction
budget. Relying on the static check alone was not chosen either. A migration that alters a column
a view reads would then have to restate or drop the view itself.

Functions and triggers are not dropped, because tables and other triggers need them. The checker
refuses a numbered migration above the cut-over that names a managed function or view, counting
statements only, not comments.

**A migration that writes a table with managed triggers decides what those triggers do.** 16
functions name a view in their body, and some are trigger functions. For example,
`trg_stock_log_INS` refreshes the price caches from `products_average_price`. While the views it
reads are dropped, such a trigger fails, so a data migration writing `stock_log` fails loudly. The
migration disables the triggers it does not want, by name
(`ALTER TABLE ... DISABLE TRIGGER <name>`), re-enables them in the same file, and leaves derived
state to a reconciler.

This applies only when a trigger reads a view that the migration's `@alters` declaration drops. The checker names those triggers from the same dependency closure
and warns the migration's author. A trigger that guards an invariant and does not read a view keeps firing,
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
- Migrations up to the cut-over are history and this record leaves them unchanged, with one
  exception below. The rule above applies to migrations after the cut-over.

**0292's reconcile call is removed** (answered question 5). The edit removes the final
`SELECT reconcile_stock_log_cache();` and keeps the function's definition. It is made under the
rule for editing a landed migration in decision 8. The reasons are as follows:

- The output is discarded on every path that produces it, because 0316 rebuilds both caches.
- The call is one statement, so decision 4's batches cannot split it. At the estimated length it
  can exceed a managed host's `statement_timeout`, and the upgrade would then never complete.
- No database that has already run 0292 is affected, because the runner records migration
  numbers, not file checksums.

Acceptance prerequisite 3 proves that the end state is identical with and without the edit.

### Decision 6: Ownership and privileges

**Until issue 1179's mechanism is accepted**, the pass keeps today's model. `victual_migrate`
creates and owns every managed object. `deploy/postgres/roles.sql` grants `victual_app` read and
write on tables and views through default privileges. Functions keep PostgreSQL's default
`EXECUTE` for `PUBLIC`, which all 108 functions have at `d997942`.

**Privileges are part of the object's file, and part of its catalog hash** (decision 3). A file states any owner, `REVOKE` and `GRANT` that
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
| Default privileges revoke `PUBLIC` `EXECUTE` for every role that creates functions, including after a drop and recreate | `roles.sql` gains a global `ALTER DEFAULT PRIVILEGES FOR ROLE ... REVOKE EXECUTE ON FUNCTIONS FROM PUBLIC` for `victual_migrate` and each owner role. Per-schema default privileges cannot remove a global grant, so it is global. Each owner role is listed because, under `SET LOCAL ROLE`, the owner role is the creating role. For `victual_migrate` only, `roles.sql` also adds `GRANT EXECUTE ON FUNCTIONS TO` the application login role, so plain functions stay callable by the application ("Plain functions and the application role" after this table). |
| `EXECUTE` granted only to the roles that need it | The file's `GRANT`s. |
| pgTAP tests, including after a function is dropped and recreated | The pass's drop path (decisions 2 and 5) is exercised in the tests, with the requirement 6 privilege tests run afterwards. |

Whether the owner role needs `CREATE` on the schema to create or replace a function differs from
operation to operation, and PostgreSQL 15 and 16 differ in role-membership rules. Acceptance
prerequisite 2 establishes this on both versions. Where the owner role needs `CREATE`, the pass,
running as the schema owner `victual_migrate`, grants it and revokes it inside the same
transaction, so the owner role holds no `CREATE` in any committed state.

**Plain functions and the application role.** A view checks `EXECUTE` on the functions it
calls as the user who reads the view. With the global revoke for `victual_migrate`, a plain
function the pass creates or recreates would be closed to `victual_app`, and every view calling
it would fail (acceptance prerequisite 2 showed this).

So `roles.sql` also gives
`victual_migrate` a default grant, `ALTER DEFAULT PRIVILEGES FOR ROLE victual_migrate GRANT
EXECUTE ON FUNCTIONS TO` the application login role, written through ADR-0063 decision 7's role
binding so it follows the configured name. A plain function is `SECURITY INVOKER`: `EXECUTE` on
it gives the caller nothing beyond the caller's own privileges, so the grant is harmless.

Each later login role that reads views, such as ADR-0059 decision 3d's domain-scoped roles, gets
the same default grant, one line in the binding.

Two rules keep that grant away from `SECURITY DEFINER` functions:

- `victual_migrate` never owns a `SECURITY DEFINER` function. The checker already requires every
  such file to name an owner role, and the pass creates it under `SET LOCAL ROLE`. A pgTAP test
  asserts that no `prosecdef` function is owned by `victual_migrate`, and the drift check
  (decision 3) reverts one that is.
- The owner roles' defaults only revoke. A `SECURITY DEFINER` function gets `EXECUTE` only from
  its file's explicit `GRANT`s.

`PUBLIC` therefore loses `EXECUTE` on every function created after `roles.sql` runs, and on the
existing ones when the cut-over recreates them. pgTAP checks that the application role can
execute every plain managed function a managed view calls, and that `PUBLIC` can execute none.
Issue 1179 and the units of issue 1182 still decide each domain's explicit grants on
`SECURITY DEFINER` functions.

### Decision 7: Rollback

A release is a schema state, as ADR-0059's consequences say. Rolling an image back does not roll
the database back.

**An older image never applies its files over a database that a newer numbered migration
changed.** When the database records a numbered migration this image has no file for, the runner
skips the pass and every other step and exits 0, as the older `migrate` initContainer does today.
The request-time check then keeps the older pod unready. The reason is that the older files can
read a column a newer migration dropped, or omit a column newer code reads. Applying them would
fail, or would break the newer pods that are still serving.

**Rolling logic back needs the operator's explicit request** (answered question 4). When the
numbered migrations match, a release changed only managed objects. Applying the older files is
then possible, because the tables are the ones both releases expect. By default the runner
applies its files only when its own **image key** is greater than or equal to the key recorded
in `schema_objects`:

- **Release version.** `version.json`'s `X.Y.Z` is compared numerically. A version with no
  suffix, and a `-MVP` version, are the release itself. `-hotfixN` sorts after its base and
  after `-hotfix(N-1)`. Any other suffix cannot be compared, so the runner refuses and logs why.
  This matches the tags in use: `v0.1.0-MVP`, `v0.2.0-MVP`, `v0.4.1-hotfix1`. Semantic
  versioning would sort `-hotfix1` before its base, which is the wrong order here.
- **Commit time.** Images built between releases share `version.json`, so the version alone
  cannot order two builds from `master`. The second part of the key is the build's commit time.
  The flake exposes it, with the source revision, to the image build (`self.lastModified`,
  `self.rev`). The image embeds both, and `schema_objects` records them.
- **Conflict.** An equal key with a different set of files is a conflict, such as two branches
  built from commits with the same time, and is refused.

A refusal leaves the older pod unready, as for a numbered rollback. An operator who wants the
older logic sets `--allow-object-downgrade` on that `migrate` run. Without the default refusal,
pods of two builds restarting during a rolling update would each reapply their own files,
alternately.

**A release applied in batches is forward only** (decision 4). A failure part-way through cannot
be undone by an image rollback. The older image finds a newer numbered migration recorded, or the
in-progress row, and stays unready until the release is completed.

The production images all come from the flake. The root `Dockerfile` builds only the
development image the test suite runs in (AGENTS.md).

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
  - a statement that cannot run in a transaction, outside the post-commit step list (decision 4);
  - a migration without an `@alters` header (decision 5).

  `DROP` of a table-bound function and `ALTER TABLE ... DISABLE TRIGGER` stay allowed.
- **A new checker for `db/pgsql/schema/`** refuses:
  - a file whose name does not match the one object it defines;
  - a second definition of a name, or an overloaded function name;
  - an `@depends` cycle;
  - a `SECURITY DEFINER` function without `SET search_path` ending in `pg_temp`;
  - a role name not written as a placeholder.

  CI compares the `@depends` headers with `pg_depend` on a built database.
- **CI checks each `@alters` header** against a catalog diff taken before and after the migration
  (decision 5). It also fails a change that deletes a managed file without a tombstone, or that
  adds a tombstone for an object that still has a file (decision 9).
- **`bin/victual-migrate`** gains `--pin`, `--unpin` and `--allow-object-downgrade`. The health
  and diagnostics output lists recent drift, pinned objects and an in-progress release
  (decisions 3, 4 and 7).
- **The pgTAP completeness list** (`.devtools/pgtap/README.md`, `check-pgtap-coverage.php`) reads
  function and trigger names from `db/pgsql/schema/` instead of from `migrations/`. The list
  stays keyed by object name, so existing rows keep their meaning. It reads `migrations/*.php`
  and the files they load only up to the cut-over, which today's checker does not do.
- **`migrations/RESERVATIONS.md`** states that a number is claimed only for a table, column,
  index, constraint, data or table-bound change. A change to a managed object alone needs no
  number. It also states the rule for editing a landed migration (answered question 5). Such an edit
  is allowed only when all of these hold:
  - every database that already ran the migration is unaffected;
  - on every path that still runs it, an upgrade rehearsal comparing the catalog and the
    affected tables with and without the edit proves the end state identical;
  - the migration's header records the edit, its date, its reason and the proof;
  - the edit removes work and never adds behaviour.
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

**Removing a managed object deletes its file and adds a tombstone, and the pass drops it**
(answered question 3). The tombstone is a line in `db/pgsql/schema/removed.list` naming the object's
kind and name and the release that removed it. At the start of the pass, a recorded object with
a tombstone and no file is dropped: triggers first, then views, then functions. A table-bound
function is the exception, because a numbered migration drops it.

A recorded object with no file and no tombstone is an error. The pass refuses to finish and names
the object, and CI refuses the change before it merges. A bad merge, a rename or an over-eager
cleanup therefore cannot silently drop an object. That matters most for a trigger that guards an
invariant: its loss would fail nothing, and the invariant would silently stop being enforced.

A tombstone may be removed once it is older than the oldest release the upgrade path supports,
`v0.2.0-MVP` today.

Issue 1157's sketch leaves drops to numbered migrations. With views dropped before numbered migrations (decision 5), a numbered drop of a view would have
nothing to drop, and a numbered drop of a function would run before the pass has removed the
objects that use it.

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
- **Drop every managed view before every release with a migration.** Rejected (decision 5): it
  locks all 50 views for the length of each such release.
- **Refuse to start on an out-of-band change.** Rejected (decision 3): an operator's emergency
  fix would block every later pod start. The pin covers the case where a fix has to stay.
- **Order images by `version.json` alone.** Rejected (decision 7): builds between releases share
  it, and semantic versioning orders `-hotfix1` before its base.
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
- **A release is atomic when it fits the server, and guarded when it does not** (decision 4).
  A release with a long data migration holds its locks until the end, and old pods wait on them
  instead of failing. A release too large for one transaction is unavailable from its first
  batch to its last, and recovers forward only.
- **Out-of-band changes are reverted, recorded and visible** (decision 3). An operator's `psql`
  fix lasts until the next pod start unless the operator pins it. A pin lasts until a release
  changes the object's file. Owner and ACL changes are caught as well as definition changes.
- **Rollback becomes possible for logic-only releases**, behind an explicit flag. It is still not
  possible past a numbered migration, as now.
- **The tooling grows.** There are two checkers, a schema comparison job, a pgTAP source change,
  the `@depends` and `@alters` checks, the tombstone check, the pin commands and the drift record. Their cost is in CI time and in rules a contributor has to learn.
- **Two copies of history remain.** The baseline and migrations up to the cut-over hold earlier
  definitions of managed objects until a later record squashes a new baseline. Anyone reading
  `db/pgsql/baseline/` for current behaviour reads the wrong file; the files' headers say so.

## Acceptance prerequisites

1. The maintainer answers open questions 1 to 6. Met 2026-12-02; see "Answered questions".
2. A spike on PostgreSQL 15 and 16, running as `victual_migrate`, shows the following:
   - the pass creating, replacing, and dropping and recreating a `SECURITY DEFINER` function
     owned by a non-login `NOINHERIT` role;
   - which privileges the owner role needs for each of those operations;
   - in no committed state does the owner role hold `CREATE` on the schema, or can `PUBLIC`
     execute the function;
   - the draft pgTAP tests for ADR-0059 decision 3c requirement 6's privilege checks pass on
     both versions.

   The spike also records two lock counts on a server with default settings: those of a full
   cut-over pass, and those of a typical release (decision 4). It confirms that no function's
   row type depends on a managed view, so a drop without `CASCADE` cannot fail for that reason
   (decision 5). Finally, it shows owner and ACL drift detected and reverted (decision 3).

   **Met 2026-12-28.** Every case passed on 15 and 16. The one finding that changed the design,
   the default revoke for `victual_migrate`, is resolved in decision 6.

   **Evidence, 2026-12-28.** The spike is
   [`.devtools/spikes/adr0060-source-files/`](../../.devtools/spikes/adr0060-source-files/README.md),
   at commit `1c8506ce`. The `pass` job of
   [workflow run 52213571762](https://github.com/datagen24/victual/actions/runs/52213571762)
   ran it against `postgres:15` (15.20) and `postgres:16` (16.16) with default settings, PHP
   8.4.29, on the pull request's merge with `master` (`233ecb38`, which adds migration 0321).
   All 15 cases gave their expected result on both versions. The output is in
   [results-pg15.txt](../../.devtools/spikes/adr0060-source-files/results-pg15.txt) and
   [results-pg16.txt](../../.devtools/spikes/adr0060-source-files/results-pg16.txt). The same
   script passed against a local PostgreSQL 16.16 at `9620790` with PHP 8.3 and a `PDO\Pgsql`
   shim.

   `bin/victual-migrate` built each database as `victual_migrate`, with the two roles from
   `roles.sql`. The superuser then ran the spike's `owner-roles.sql`. It creates the seven
   owner roles of ADR-0063 decision 6 as `spike_<suffix>`, `NOLOGIN NOINHERIT`, with
   `victual_migrate` a member that can `SET ROLE` and does not inherit. On 16 the grant is
   `WITH INHERIT FALSE, SET TRUE`; on 15 it is a plain grant to the `NOINHERIT` role. It also
   adds decision 6's global default revoke of `PUBLIC` `EXECUTE` for `victual_migrate` and each
   owner role.

   - **Privileges per operation.** `privileges.php` ran each operation on a `SECURITY DEFINER`
     SQL function under four sets of schema privileges for the owner role, and rolled each
     probe back. The results were the same on 15 and 16:

     | Operation | What the owner role needs on schema `public` |
     |---|---|
     | Create as the owner, through `SET LOCAL ROLE` | `CREATE`. With `check_function_bodies` on, `USAGE` as well, because a SQL body is parsed at creation |
     | Create as `victual_migrate`, then `ALTER FUNCTION ... OWNER TO` the owner (ADR-0063 decision 5) | `CREATE` |
     | Replace as the owner | The same as create |
     | `REVOKE` and `GRANT` as the owner | `USAGE`, to resolve the function's name |
     | Drop as the owner | `USAGE` |
     | Drop as `victual_migrate`, without `SET ROLE` | Nothing. The schema's owner can drop any object in it |
     | Replace, or `REVOKE`, as `victual_migrate` without `SET ROLE` | Refused in every configuration: `must be owner of function` and `permission denied for function` |
     | `ALTER FUNCTION ... OWNER TO` from one owner role to another | Refused in every configuration. As the old owner, 16 answers `must be able to SET ROLE` and 15 `must be member of role`; as `victual_migrate`, `must be owner of function` |

     To run the function, the owner role also needs `USAGE` on `public` and `SELECT` on the
     table it reads. pgTAP test 5 shows the call failing without the `SELECT`. The pass
     therefore grants `CREATE` inside its transaction only, and the owner holds `USAGE`
     permanently.
   - **Create, replace, and drop and recreate.** The prototype pass applied three versions of
     `spike_stock_on_hand(integer)`, owned by `spike_stock_owner`: version 1, a body change
     (replaced in place), and a result-type change. For the last, `CREATE OR REPLACE` failed
     with SQLSTATE `42P13`, the pass rolled back to a savepoint, dropped the function and
     created it again. Each apply committed in under 10 ms holding 16 to 18 lock entries. A
     second run with an unchanged file applied nothing.
   - **No unsafe committed state.** After every commit, no owner role held `CREATE` on
     `public`, `PUBLIC` could not execute the function, `victual_app` could, and
     `spike_intruder` could not. While the pass's transaction was open, a second session read
     the committed catalog: the owner's `CREATE` was false at every point. During the create,
     the function was not visible and `victual_app` got `42883`. During the replace and the
     drop and recreate, `victual_app` kept calling the committed version. The result-type
     version's file has no `REVOKE ... FROM PUBLIC`, and after the drop and recreate `PUBLIC`
     still could not execute it, because of the global default. The negative control used an
     owner without that default and a file without the `REVOKE`. Its committed ACL was
     `PUBLIC=EXECUTE`, and the check reported it unsafe.
   - **Draft pgTAP tests.** `tests/requirement6-privileges.sql` has 24 tests for requirement
     6's privilege items. They passed on both versions after the drop and recreate and again
     after the drift cases. With the ACL drift in place they failed tests 2, 8 and 10. The
     domain-scoped login roles of ADR-0059 decision 3d do not exist yet, so `victual_app`
     stands in for them.
   - **Lock counts**, against decision 4's budget on a default server:
     `max_locks_per_transaction` × `max_connections` = 64 × 100 = 6,400. PostgreSQL's own
     sizing of the shared lock table also counts worker and WAL-sender slots, which gives 7,808
     with the default settings, so the budget is the smaller figure. Each count is the lock
     entries one transaction held before it ended.

     | Case | Objects | Lock entries, 15 and 16 | Share of 6,400 |
     |---|---|---|---|
     | Full cut-over: every view dropped without `CASCADE`, 108 functions replaced, 50 views created, 76 triggers created or replaced | 234 | 511 | 8.0% |
     | Release `@alters chores, chores_log` | 5 views | 59 | 0.9% |
     | Release `@alters stock, stock_log`, with 3 functions changed | 25 views, 3 `INSTEAD OF` triggers | 232 | 3.6% |
     | Release `@alters products`, with 1 function changed | 26 views, 3 triggers | 221 | 3.5% |

     Prerequisite 3 below records the whole upgrade from `v0.2.0-MVP` in one transaction.
     On the upgraded rehearsal database, the `stock, stock_log` release's data statement failed
     with `42P01`, `relation "products_average_price" does not exist`, while the views were
     dropped. With `stock_log_upd` disabled by name it updated 10 rows. Decision 5 states both.
   - **Row types.** No function takes, returns or depends on a view's row type or on a view,
     no function has a `BEGIN ATOMIC` body, and no column has a view's row type. The only
     `pg_depend` rows that reference a view are rewrite rules (`pg_rewrite`: 50 internal, and
     185 normal on 16 and 235 on 15), its own row type (`pg_type`, 50), and the three
     `INSTEAD OF` triggers on `stock_next_use` (`pg_trigger`, 3, auto). Every `DROP VIEW`
     without `CASCADE` in the cut-over succeeded.
   - **Drift.** The superuser changed the function out of band four times: `GRANT EXECUTE` to
     `PUBLIC` and to `spike_intruder`, owner to `spike_household_owner`, owner to the
     superuser, and a new body with `search_path = public, pg_temp`. Each time the pass
     reported the catalog hash mismatch (recorded `740c8a53…`, found a different hash),
     reverted the function to its file, and wrote a `spike_schema_drift` row. The revert needs
     two steps that decision 3 does not state:
     - `CREATE OR REPLACE` keeps an existing ACL, so replaying the file's `GRANT`s would leave
       an out-of-band grant in place. The pass first revokes everything from every grantee in
       the function's ACL other than its owner.
     - An owner cannot be moved from one owner role to another (the table above). The pass
       drops the function as `victual_migrate`, the schema's owner, and recreates it as the
       file's owner. A function with a dependent trigger or view cannot be dropped that way
       without `CASCADE`. That case was not exercised.
   - **Default privileges for `victual_migrate`.** With decision 6's global revoke in place for
     `victual_migrate`, a plain function that `victual_migrate` creates afterwards is not
     executable by `PUBLIC`. A view over it answers `permission denied for function` to
     `victual_app`. Decision 6's last paragraph kept `PUBLIC` `EXECUTE` until issue 1179; the
     default revoke removed it from every function created or recreated after `roles.sql`
     changes. The maintainer decided on 2026-12-28 to keep the revoke and add a default grant
     to the application role, with `victual_migrate` never owning a `SECURITY DEFINER`
     function (decision 6, "Plain functions and the application role").
3. The upgrade rehearsal (`.devtools/pgsql/upgrade-rehearsal/rehearse.sh`) from `v0.2.0-MVP`,
   at a realistic ledger size, does the following:
   - it passes, and records its elapsed time and the mode decision 4 chose;
   - it is run once with batched mode forced and killed mid-batch, and the next run resumes and
     completes while `SchemaVersionMiddleware` answers 503 in between;
   - it is run with and without the 0292 edit, and shows identical catalogs and cache contents
     (decision 5), with the elapsed time of each.

   The record names each run.

   **Met 2026-12-28, as far as a prototype can show it; the rest is a merge gate on issue
   1157.** The comparison with and without the 0292 edit is met in full. The mode decision and
   batched kill-and-resume are met for the mechanism, by the prototypes below: the budget check
   chose one transaction, and a batch killed with SIGKILL rolled back and resumed to an
   identical schema.

   The cases that test the implementation itself are listed under "What
   needs issue 1157's implementation". A migration has no switch to leave off, so they gate the
   merge rather than a release: issue 1157's implementation does not merge until they pass.

   **Evidence, 2026-12-28.** The scripts are the spike's
   [`rehearsal.sh`](../../.devtools/spikes/adr0060-source-files/rehearsal.sh) and
   [`run-rehearsal-pass.sh`](../../.devtools/spikes/adr0060-source-files/run-rehearsal-pass.sh).
   The realistic size ran locally on PostgreSQL 16.16 with default settings, on this branch
   over `master` at `9620790` (migrations up to 0320), with PHP 8.3.6 and a `PDO\Pgsql` shim.
   It is too long for a pull request's CI: the unedited upgrade alone took 77.6 minutes. The
   log is
   [results-rehearsal-pg16-local.txt](../../.devtools/spikes/adr0060-source-files/results-rehearsal-pg16-local.txt).
   The `rehearsal` job of
   [workflow run 52213571762](https://github.com/datagen24/victual/actions/runs/52213571762)
   ran the same scripts with a small ledger on `postgres:15` and `postgres:16`, at commit
   `1c8506ce` merged with `master` (migrations up to 0321). Its output is in
   [results-rehearsal-small-pg15.txt](../../.devtools/spikes/adr0060-source-files/results-rehearsal-small-pg15.txt)
   and
   [results-rehearsal-small-pg16.txt](../../.devtools/spikes/adr0060-source-files/results-rehearsal-small-pg16.txt).

   The fixture is not `rehearse.sh`'s. That script needs Podman, which the machine that ran
   this did not have, and its `generate.php` writes 225 ledger rows. `rehearsal.sh` runs the same
   `generate.php` at `v0.2.0-MVP`, then grows the ledger with
   `.devtools/pgsql/ledger-generator.php` run against the `v0.2.0-MVP` code: 80 more products
   over 1,000 days. The source at migration 288 had 18,426 `stock_log` rows, 2,317 `stock` rows
   and 90 products, all with ledger rows. Two adjustments were needed, and the script header
   gives both:
   - At migration 288, every booking reads 0267's quadratic `stock_edited_entries`, so the
     generator does not finish at this size. The script replaced the view with 0302's
     definition, which returns the same rows, for the 590 s the generator ran. It then restored
     0267's text and confirmed the schema dump identical to the one before the swap. The price
     caches were then refilled from the views under 0267's definition, in 61 s.
   - At migration 288 a trigger on `products` makes `lastInsertId()` return another table's
     id, so the copy of the generator reads ids with `RETURNING`.

   - **The 0292 edit.** Two copies of the source were upgraded with `bin/victual-migrate`: one
     with the tree's `migrations/0292.pgsql.sql`, and one from a worktree whose 0292 lacks the
     line `SELECT reconcile_stock_log_cache();`. The script checks that the edit is that one
     line, and that the edited worktree loads `DatabaseMigrationService` from itself.

     | Ledger, PostgreSQL | Unedited upgrade | Edited upgrade |
     |---|---|---|
     | 18,426 rows, 16.16, local | 4,655.72 s | 4.93 s |
     | 734 rows, 15.20, CI | 3.20 s | 0.71 s |
     | 734 rows, 16.16, CI | 2.92 s | 0.67 s |

     The ADR's estimate of about 53 minutes at the larger size was low: the reconcile took
     about 77 minutes for 90 products. It finished because `statement_timeout` was at its
     default of 0.

     The two upgraded databases had identical normalised schema dumps (9,649 lines). All 89
     tables were identical row for row, with two kinds of value normalised:
     - Timestamps the upgrade itself stamps from the clock (32 in `migrations`, 1 in `roles`,
       1 in `system_db_changed_time`).
     - In the two price caches and `stock_booking_lots`, the identity `id`, and numbers to 12
       significant digits, as the upgrade rehearsal's `verify.py` compares the caches.

     Compared exactly, `cache__products_last_purchased` and `stock_booking_lots` (without its
     `id`) were identical. Migration 0304 inserts `stock_booking_lots` without `ORDER BY`, so its
     ids follow the plan. In `cache__products_average_price`, 61 of the 90 averages differed in
     their last bits, with a largest relative difference of 7.6 × 10⁻¹⁶.

     The edit does not cause that difference:
     - Each database's `products_average_price` view returned identical prices, and the edited
       database's cache matched its view.
     - A copy of the unedited database with 0316's refill run again matched the edited
       database exactly.
     - On the small ledger in CI, every price was identical exactly, on both versions.

     A negative control moved one cached price by 0.0001, and the comparison reported that
     table.
   - **Elapsed time and mode at that size.** `upgrade-one-txn.php` ran, in one transaction on a
     fresh copy of the source with the 0292 edit: the 32 pending migrations, a cut-over pass
     over 108 functions, 50 views and 76 triggers, and the two price-cache reconcilers. It took
     5.4 s: 4.6 s of migrations (3.1 s of them 0304's lineage backfill), 0.10 s of pass and
     0.75 s of reconcilers. It held 2,079 lock entries before commit, 32.5% of the budget of
     6,400, so decision 4 chooses one transaction. The small ledger in CI held 2,131 entries on
     15 and 2,079 on 16, one more migration included. The count depends on the objects and
     not on the ledger's size. Without the edit, the reconcile's 77 minutes would run inside
     the same transaction, with those locks held.
   - **Batched mode, killed and resumed, with the prototype.** `batched.php` applied a
     cut-over pass in 10 committed batches on a copy of the upgraded database. It first
     committed a `spike_schema_release` row. It was killed with SIGKILL inside batch 5, the
     views of dependency depth 2, while that batch's transaction was open and idle. The server
     rolled that batch back, and no backend stayed in the transaction. 38 of 50 views were
     present, the in-progress row named batch 4 as the last committed, and a read of
     `products_last_purchased` failed with `relation "products_last_purchased" does not
     exist`. The second run resumed at batch 5 and completed. The last batch ran the
     reconcilers and deleted the row in one transaction. The schema dump afterwards matched
     the dump before the release apart from the prototype's two tables, and the average-price
     cache was identical by content. CI gave the same result on 15 and 16.

   **What needs issue 1157's implementation.** Nothing above runs the real pass. The
   following cannot be shown until issue 1157 exists:
   - the rehearsal passing with `bin/victual-migrate` applying `db/pgsql/schema/` files and
     `schema_objects`, and logging the mode it chose from its own budget check and margin;
   - batched mode as decision 4 defines it, where each batch commits numbered migrations
     together with the objects they affect. The prototype batches the managed objects only;
   - `SchemaVersionMiddleware` answering 503 while the in-progress row is present. Today's
     middleware compares migration numbers only, so with every migration recorded it does not
     answer 503 for the prototype's row or for the 12 missing views.

   **The merge gate (maintainer, 2026-12-28).** Issue 1157's implementation pull request does
   not merge until it shows all of the following:
   - the rehearsal job runs the real pass in CI on PostgreSQL 15 and 16, from `v0.2.0-MVP`, and
     logs the mode chosen by the pass's own budget check;
   - a batched run is forced, with numbered migrations inside the batches, killed with SIGKILL
     mid-batch and resumed, and its end state matches the one-transaction run;
   - during the interruption, an HTTP probe against the running application gets 503 from
     `SchemaVersionMiddleware` on every request, not only a check that the database row exists;
   - a run at the realistic size is recorded in the pull request with its elapsed time, locally
     if CI is too slow.

   The rehearsal job stays in CI afterwards, so a later release that breaks resume fails CI.

   The rehearsal's existing checks in `verify.py` were not run on this fixture: `rehearse.sh`
   drives Podman containers.

## Answered questions

The maintainer answered these on 2026-12-02. The decisions above carry each answer.

1. **One transaction per release, or a commit per migration?** Neither alone. A release is never
   observed partly applied. It is one transaction when its lock footprint fits the server, and
   guarded, resumable batches otherwise (decision 4). The maintainer's principle: avoid
   inconsistent database states, within the limits of a base-configured PostgreSQL server.
2. **Drop all managed views before the numbered migrations above the cut-over?** No. Only the
   views that depend on the tables a migration declares in `@alters` are dropped. The cut-over
   and `@alters *` drop all of them, and CI verifies each declaration (decision 5).
3. **Does the pass drop objects whose file was deleted?** Yes, when a tombstone records the
   removal. A missing file without a tombstone fails the pass and CI (decision 9).
4. **Refuse an older image's files by default?** Yes. The comparison key is the release version
   under an explicit suffix rule, then the build's commit time. An unknown suffix, or an equal
   key with different files, is refused (decision 7).
5. **Edit migration 0292 in place to drop its reconcile call?** Yes, under a written rule for
   editing a landed migration, proven by the upgrade rehearsal (decisions 5 and 8; prerequisite
   3). The maintainer decided on 2026-12-28 to make the edit ahead of issue 1157, in
   [pull request 1223](https://github.com/datagen24/victual/pull/1223), with the rule in
   `migrations/RESERVATIONS.md`.
6. **Revert out-of-band changes, or refuse to start?** Revert, record and surface. Owner and ACL
   are covered, security-relevant drift is a security event, and an operator can pin an
   emergency fix until a release changes the object's file (decision 3).
