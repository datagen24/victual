# Data model

Victual stores everything in one PostgreSQL database: tables defined in DDL, views layered
on top of them, and triggers that stand in for the constraints the schema does not declare.

The DDL files define 85 tables and 50 views, with 75 triggers, counted 2026-10-11 at commit
`41fae4a2` with the file-based script in the
[diagram generator's README](../.devtools/diagrams/README.md).

A migrated database holds two
more base tables, which are created at run time and appear on no diagram: `migrations`
(by `DatabaseMigrationService`) and `system_db_changed_time` (by `PostgresDialect`).
The catalogue was last read on 2026-10-06 against PostgreSQL 16.15 after `bin/victual-migrate` on branch `claude/opus5_stock-entry-label-revival-53a24c`, at migration 0304 and before migrations 0305 to 0307: 74 base tables, 50 views, 67 triggers. It has not been read since, so the live count for the current schema is not measured here; the query is in the diagram generator's README.

This document names what is where; the twelve diagrams listed below show how the pieces
connect.

Two facts shape every diagram below:

- **Few foreign keys are declared outside the label and consumption subsystems.** Of the 76
  declared in the schema, 36 belong to the label tables (plans [25](plans/25-label-infrastructure.md)
  and [27](plans/landed/27-label-templates-and-rendering.md)) and 30 to the consumption tables
  (migrations 0305 to 0307, counted as `REFERENCES` clauses outside comments on 2026-10-11; the
  other 46 were read from `pg_constraint` on 2026-10-06). The other ten are
  `api_keys.rotated_from_id`, `locations.storage_class_id`, `locations.tare_qu_id`,
  `permission_fields.permission_name`, two on `product_location_min_stock`, and the four
  role join keys in [`db/pgsql/roles-schema.sql`](../db/pgsql/roles-schema.sql) —
  `role_permissions` to `roles` and to `permission_hierarchy`, `user_roles` to `users` and
  to `roles`. Every other `*_id` column is a reference by convention. Referential integrity is maintained by
  the service layer and by triggers such as `remove_recipe_from_meal_plans` and
  `remove_items_from_deleted_shopping_list`, which delete dependents when a parent row
  goes. A `DELETE` issued outside those paths leaves orphans, and nothing in the engine
  stops it.
- **Views are the read model.** The `uihelper_*` and `*_resolved` views carry the joins and
  the derived amounts; services and controllers read them the same way they read tables,
  through LessQL. Three of them are expensive enough that triggers materialise them into
  `cache__*` tables instead.

## The diagrams

Each file is a self-contained HTML page — open it in a browser, no server and no build
step. Scroll horizontally on a narrow screen to see the full diagram.

| Diagram | Shows |
|---|---|
| [Data access · from request to engine](diagrams/orm-stack.html) | How a request reaches the database: controllers and services, LessQL, `DatabaseService`, the dialect, and the work deferred to commit. |
| [Schema map](diagrams/schema-map.html) | All 92 tables as eight clusters, and the columns by which one cluster names another's rows. |
| [Stock & products](diagrams/erd-stock.html) | The hub cluster: `products` and the seven tables around it, including `product_substitutions`. |
| [Places](diagrams/erd-locations.html) | Locations and their tree, storage classes, stores, shopping lists, and per-location minimums. |
| [Recipes & meal plan](diagrams/erd-recipes.html) | Recipes, their line items, recipe nesting, and the meal plan. |
| [Identity](diagrams/erd-identity.html) | Users, sessions, API keys (type, read-only flag, rotation), and user settings. |
| [Access](diagrams/erd-access.html) | Tables for role assignments, direct grants, permission inheritance and field visibility. |
| [Permission tree](diagrams/permission-tree.html) | Every permission and its immediate parent. Select a parent to see the permissions it grants. |
| [Household](diagrams/erd-household.html) | Chores, tasks, batteries, and the userfields pair that can attach to any of them. |
| [Labels](diagrams/erd-labels.html) | Label identity, templates and their versions, media profiles, captures, render requests and artifacts. |
| [Printing](diagrams/erd-printing.html) | Workers, drivers, printers, print jobs, attempts, and evidence. |
| [Consumption](diagrams/erd-consumption.html) | Private consumption recipes, their lines and shares, source mappings, and the events that book them. |
| [Refills](diagrams/erd-refills.html) | Refill rules, fills, reorder dates, orders, and notice acknowledgements for a consumption recipe. |

An entity-relationship diagram holds at most eight entities before it stops being
readable, which is why the schema is split across ten of them rather than drawn once.
Where a diagram references an entity that another diagram owns, the field is marked `↗`.

## Data access

Business logic lives in `services/`; routes in `routes.php`. Controllers and services hold
the same LessQL connection, so there are two entry points into the database and a single
PDO connection underneath both.

- **`BaseService`** hands every service subclass `DatabaseService::GetInstance()->GetDbConnection()`
  in its constructor, and `GetInstance()` makes each subclass a singleton.
  **`BaseController`** takes the same connection in its constructor unless it opts out.
- **LessQL** — the `berrnd/lessql` fork of `morris/lessql`, pinned at `dev-master-fork` —
  is the whole ORM. There are no model classes: `$this->DB->products()->where(...)`
  resolves the table name at call time, which is why a view is queryable through exactly
  the same call as a table. `GenericEntityApiController` depends on that — it substitutes
  the entity name from the URL directly, gated by the `ExposedEntity` enums in
  `victual.openapi.json`. Primary keys are inferred from column names, so the two tables
  with composite keys, `user_roles` and `role_permissions`, are declared explicitly through
  `setPrimary()` in `DatabaseService::GetDbConnection()`.
- **`DatabaseService`** owns the single PDO connection, the LessQL wrapper, and the
  dialect. Its query callback fires on every LessQL statement, and `ExecuteDbStatement()`
  covers the raw SQL that bypasses LessQL, so change tracking sees both. It also owns
  transaction nesting (`InTransaction()` counts depth; only the outermost commits) and
  `RunAsBookkeeping()`, which suppresses change tracking for writes that are not user data.
- **`PostgresDialect`** holds everything engine-specific: identifier quoting, advisory
  locks for migrations and publications, the `REGEXP`/`LIKE` rewrites, and the db-changed
  timestamp. It is reached only through `DatabaseService::GetDialect()`.
- **Around the outermost commit**, registered work runs. The outbox row is written inside
  the transaction, just before it commits, so an event exists if and only if the change
  does. MQTT state publication and the Influx booking-event writer run after the commit, at
  the end of the request. All three are independently configurable.
- **The label services** take the raw PDO connection and run hand-written SQL on it, which
  LessQL's query callback never sees. Their controllers therefore open the transaction
  through `DatabaseService::InTransaction()` (`BaseApiController::InRequestTransaction()`)
  and call `DatabaseService::MarkDbChanged()` after a commit that wrote, so the db-changed
  time advances. Worker polling — claims, heartbeats, registration, printer status —
  deliberately does not.

`services/Database/` also holds the pieces that operate on stored values rather than on
queries. These are `StoredHtmlPurifier` (re-purifies rich text already in the database),
`StoredApiKeyHasher` (hashes keys stored in plaintext by an older version),
`ColumnTypeManifest` (semantic types for columns the catalogue cannot classify, used by
the API's generic filter validation), and `DatabaseImporter`.

## Concurrency: the stock advisory lock

This section records the policy the code implements (issue #458, shipped for
0.2.0-MVP: `docs/releases/0.2.0-MVP.md` lists "stock bookings of the same product are
serialised with a transaction-scoped advisory lock"). No ADR or plan owns this decision;
it is written down here because it did not exist anywhere outside the code comments.

Every `StockService` booking path takes a transaction-scoped PostgreSQL advisory lock on
the product it is about to read and write. It takes the lock before reading the
`stock` / `stock_log` state its decision depends on. This closes a read-then-write race
(issue #458): two concurrent bookings of the same product could otherwise both read the
pre-write state and both pass whatever check that state supports. Together they could then
do something neither read alone justified — an over-consume past zero, or an undo racing
the very booking its own guard exists to catch.

- **Mechanism:** `pg_advisory_xact_lock(classid, objid)`
  (`services/Database/PostgresDialect.php:340`), keyed on a fixed class id,
  `STOCK_BOOKING_ADVISORY_LOCK_CLASS` (`PostgresDialect.php:45-52`, the ASCII bytes of
  `"vicS"`, `0x76696353`) and the product id as the object id. PostgreSQL's single-bigint
  form (`WithMigrationLock()`, `WithPublicationLock()`) and its two-integer form use
  separate key spaces that never overlap, regardless of the class id
  ([PostgreSQL: Advisory Lock Functions](https://www.postgresql.org/docs/current/functions-admin.html#FUNCTIONS-ADVISORY-LOCKS)),
  so this lock cannot collide with either of those two locks.
- **Scope: transaction, not session.** It releases automatically at the commit or
  rollback of whichever transaction is open when it is taken, wherever in the call graph
  that was, not when the innermost call returns. This matters because
  `DatabaseService::InTransaction()` lets an inner call join a transaction its caller
  already opened: `RecipesService::ConsumeRecipe()` calling `ConsumeProduct()` per
  ingredient, `UndoTransaction()` calling `UndoBooking()` per line, `OpenProduct()` calling
  `TransferProduct()` on "move on open." A lock taken by an inner call therefore has to
  survive until the outermost commit, not the inner call's return. Locking the same
  product again in the same transaction is a no-op, not a self-deadlock.
- **Caller-facing API:** `DatabaseService::LockProductStock(int $productId)`
  (`DatabaseService.php:374`) throws a `LogicException` if called with no transaction
  already open, because a transaction-scoped lock taken outside one releases before the
  caller's next statement runs — indistinguishable from not locking at all except that it
  looks like it worked. `DatabaseService::LockProductsStock(array $productIds)`
  (`DatabaseService.php:387-407`) locks a set of products in ascending numeric order. That
  ordering is required, not a style choice: it is what lets two callers touching an
  overlapping product set (`MergeProducts()`, `ConsumeRecipe()` over several ingredients)
  avoid deadlocking against each other. Both always request their first conflicting lock
  in the same order.
- **Blocking, not refusing:** `pg_advisory_xact_lock` blocks until it can be taken; a
  second booking waits behind the first rather than being refused.
- **Undo and the label import lock:** an undo whose bookings include a whole-row
  consumption that retired a stock-entry label takes `LabelIdentityService::IMPORT_LOCK`
  after its product locks and before any location lock, once per outermost undo
  ([ADR-0037](adr/0037-an-undo-of-a-whole-row-consumption-revives-the-stock-entry-label-it-retired.md)
  section 7). An undo with no such booking takes no import lock.
- **SQLite:** `SqliteDialect::LockProductStock()` is a deliberate no-op
  (`services/Database/SqliteDialect.php:167`), for the same reason as the migration and
  publication locks — under [ADR-0008](adr/0008-postgresql-only-runtime-engine.md) SQLite
  is not a concurrent runtime engine, so there is no second stock booking to interleave
  with.

**Open architectural questions** (unresolved; for the maintainer, not decided here):

1. No ADR or plan records this decision; it exists only in code comments and, as of this
   write-up, here. Whether it needs a formal ADR — alongside
   [ADR-0007](adr/0007-auth-state-outlives-the-process.md) and the other concurrency
   decisions already recorded — is undecided.
2. The lock is per-product. A caller that must touch more than one product in a
   transaction is required to call `LockProductsStock()` up front, in ascending order,
   before writing any of them. Nothing in the type system enforces that a new booking path
   added later does this correctly. A future write path that locks late or out of order
   would reintroduce the race or a deadlock silently.
3. The lock protects `StockService` write paths specifically. `stock` is in
   `ExposedEntityNoEdit` in `victual.openapi.json`, so `GenericEntityApiController` refuses
   a direct write to it; whether every other route that can reach `stock` / `stock_log` —
   present and future — goes through a `StockService` method that takes this lock was not
   independently audited as part of this write-up.

## The tables

`migrations` is not listed: `DatabaseMigrationService` creates it on every engine before
the baseline loads, because it is what records that the baseline was applied.

Migration 0305 (2026-10-09) adds five tables, migration 0306 (2026-10-09) a sixth and migration
0307 (2026-10-10) five refill tables, all listed under *Private consumption* below.

**Stock & products (18)** — `products`, `product_groups`, `product_barcodes`,
`product_substitutions`, `quantity_units`, `quantity_unit_conversions`, `locations`,
`storage_classes`, `product_location_min_stock`, `shopping_locations`, `stock`, `stock_log`,
`stock_entry_origins`, `stock_row_lots`, `stock_booking_lots`, `stock_booking_idempotency_keys`,
`shopping_list`, `shopping_lists`.

`stock` holds current entries and `stock_log` is the append-only ledger; a consumed entry
disappears from `stock` while its bookings stay in the ledger the views read.
`shopping_lists.shopping_location_id`, `products.default_shopping_list_id` and
`recipes.default_shopping_list_id` (migration 0286,
[plan 05](plans/05-store-shopping-lists.md)) tie a list to a store and name the list a
product or recipe adds to by default; like the other references they are by convention.

`stock.legacy_zero_price` and `stock_log.legacy_zero_price` (migration 0315,
[issue 774](https://github.com/datagen24/victual/issues/774),
[ADR-0045](adr/0045-an-unknown-stock-value-is-distinguishable-from-a-known-zero.md)) mark a
stored price of `0` that is read as unknown rather than free. Earlier releases stored `0` for a
blank price, so the upgrade marks every zero it finds, and an import marks the source's zeros
unless the operator passes `--legacy-zero-prices=known`. The marker never changes the stored
price, is `1` only on a row priced exactly `0`, is copied by every booking built from another
row, and never reaches the API. `price_interpretation_reports` records each upgrade or import
that applied the reading: the policy, the rule and the number of rows per table.

`stock_booking_idempotency_keys` (migration 0314, [issue 775](https://github.com/datagen24/victual/issues/775),
[ADR-0046](adr/0046-stock-bookings-accept-an-optional-idempotency-key.md)) remembers the
`Idempotency-Key` of a purchase, consume, transfer, open or inventory request for seven days:
the user, the operation, the key, a fingerprint of the request and the transaction id it
booked. A retry with the same key replays that transaction instead of booking again. The
row is written in the booking's transaction, it is not an exposed entity, and the importer
clears it because an import replaces the `stock_log` rows it names.

`stock_entry_origins` (migration 0267) links an entry split off by a partial open back to
the purchase it came from, because the split entry has no `stock_log` row of its own.

`stock_row_lots` and `stock_booking_lots` (migration 0304,
[ADR-0036](adr/0036-stock-quantities-are-attributed-to-the-bookings-that-added-them.md))
attribute stock to the bookings that added it. A lot is the units one addition booking
introduced, named by that booking's `stock_log.id`. `stock_row_lots` is current state: how
much of each lot a `stock` row holds, with a `NULL` lot for quantity whose lot is unknown
(the pool). `stock_booking_lots` is the record: how much of each lot a booking added, removed
or moved.

`StockLineageService` writes both tables under the product lock. The maintenance merge moves
contributions and rewrites no booking, and an undo finds a booking's units by lot.
`stock_lineage_violations()` reports invariants I1 to I3. Neither table is an exposed entity,
and nothing on the wire changed.

`locations` is a tree since migration 0273 ([plan 08](plans/landed/08-nested-locations.md)):
`parent_location_id` is a reference by convention like every other, and `locations_resolved`
is the recursive view over it, one row per (ancestor, descendant) pair plus each location
paired with itself at depth 0, carrying the descendant's display path. Its name is unique
only among siblings — `UNIQUE NULLS NOT DISTINCT (parent_location_id, name)`, which is why
the engine minimum is PostgreSQL 15. Three guards stand in for the constraints the shape
would need: `check_location_parent` refuses a cycle and a chain past
`hierarchy_depth_limit()`, and `guard_location_children` refuses deleting a parent.

`storage_classes` (migration 0274, [plan 23](plans/landed/23-storage-classes.md)) is how cold a
location is kept — Deep freeze, Freezer, Fridge, Cooler, Ambient, seeded in PHP per
[ADR-0003](adr/0003-seed-data-in-php.md) and user-extensible beyond those five.
`locations.storage_class_id` references it and is nullable; NULL means unclassified, which
is every location's meaning before this migration and stays available afterwards (question
3). `is_freezer` keeps its exact meaning and is derived from the chosen class's
`treats_as_freezer` in the write path (`GenericEntityApiController::WithDerivedIsFreezer()`)
rather than a trigger, because the importer never sets a class at all and there is nothing
for a trigger to fire on. An unclassified location keeps the flag independently editable.

`product_groups` is a tree since migration 0278 ([plan 30](plans/landed/30-nested-product-groups.md),
[ADR-0023](adr/0023-taxonomy-is-groups-packaging-is-parent-product.md)): the catalogue's
taxonomy — Spices / Garlic / Fresh, Dairy / Cheese — lives in `parent_product_group_id`, the
same shape and the same recursive `product_groups_resolved` view as `locations`, sharing
`hierarchy_depth_limit()`. `products.parent_product_id` keeps its separate, unrelated meaning
(ADR-0023 decision 2): the same product in different packagings, one level deep, enforced by
`trg_enfore_product_nesting_level`. A group may hold products and subgroups at once with no
special case, since `product_group_id` and `parent_product_group_id` are independent columns
(ADR-0023 decision 6) — `Garlic` can be both a product's group and a subgroup's parent in the
same row.

**Identity & access (19)** — `users`, `user_settings`, `user_settings_defaults`,
`sessions`, `api_keys`, `user_permissions`, `permission_hierarchy`, `permission_fields`,
`roles`, `role_permissions`, `user_roles`, `login_attempts`, `user_identities`, `oauth_clients`,
`oauth_grants`, `oauth_signing_keys`, `oauth_link_requests`,
`oauth_sessions`, `oauth_login_settings`.

`sessions.origin` is `login` for a session somebody logged in to. The other values are for sessions
the host keeps for a user no login page asked, one per user and origin: `reverse_proxy` and
`default_user`. Nothing writes those two yet ([#1179](https://github.com/datagen24/victual/issues/1179)).

`permission_hierarchy` is a self-referencing tree: holding a parent permission grants every
child. `permission_tree` expands it and `user_permissions_resolved` unions direct grants
with grants inherited through roles, which is the view every authorisation check reads.

Migration 0325 ([plan 47](plans/47-oauth-implementation.md) piece 1) adds the tables that OAuth
access tokens need. The API reads them when an OAuth issuer is configured. None is an exposed entity.

- `user_identities` maps an identity provider's `(issuer, subject)` to a user. It is the only way
  a token becomes a user.
- `oauth_clients` holds one row per client registration. A slot has at most one live client, and a
  freed row stays so that its slot can wait out the quarantine. The registration token is stored
  encrypted.
- `oauth_grants` holds what one user lets one client do: a list of scopes that a token can narrow
  and never widen, and when the grant was revoked.
- `oauth_signing_keys` caches each issuer's key set, with the time of the last fetch attempt.

Migration 0329 (piece 5) adds `oauth_grants.used_scopes`, the scopes of the tokens accepted so far,
which the "Connected apps" page shows. The ceiling cannot say that, because every client may ask
for all of them.

Migration 0328 (piece 3) adds `oauth_link_requests`, the account link a browser session has started
and not finished. A session has at most one, which ends with the session, when it is used, or after
ten minutes. It holds the hash of `state`, the nonce and the PKCE verifier.

Migration 0331 (piece 8) adds two tables:

- `oauth_sessions` marks the sessions that signing in through Keycloak opened. It holds the issuer,
  the subject and the ID token, which logging out sends to Keycloak. A row ends with its session.
- `oauth_login_settings` holds one row, or none until an administrator changes the setting: whether
  everyone but administrators has to sign in through Keycloak.

An import clears both, and `user_identities`, `oauth_grants` and `oauth_link_requests`, because it
replaces the users and sessions they name. It keeps `oauth_clients` and `oauth_signing_keys`, which
describe this installation's own identity provider.

**Schema `victual_auth` (6, outside `public`)** — `role_binding`, `principal_context`,
`api_key_types`, `package_versions`, `event_types`, `auth_audit`. `principal_context` holds who each running transaction acts for,
is unlogged, and has no meaning once the transaction ends. `api_key_types` says which kinds of API key
a user can issue, and which stand for a fixed package of leaves that `package_versions` lists.
[ADR-0063](adr/0063-a-transactions-principal-is-established-once-through-gated-database-entry-points.md)
owns all but `role_binding` and `auth_audit`, and the application reaches them only through functions.

`event_types` lists the events that functions in the database may record, with the area each
belongs to and its versions. Such a function calls its own area's `record_<area>_event()`, which
fills `outbox.event_version`. The list is empty and the host still writes every event itself, with no
version, until issues [#1171](https://github.com/datagen24/victual/issues/1171) and
[#1178](https://github.com/datagen24/victual/issues/1178)
([ADR-0063](adr/0063-a-transactions-principal-is-established-once-through-gated-database-entry-points.md) decision 6).

`auth_audit` is the history of authentication events
([ADR-0067](adr/0067-victual-signs-people-in-through-keycloak-and-links-accounts-explicitly.md)
decision 8). The one event written today is the first use of an OAuth access token. The
application may add and read rows and nothing else, and a trigger refuses every change.
`bin/victual-migrate` deletes rows older than `AUTH_AUDIT_RETENTION_DAYS`. The user, actor and
grant are plain numbers without a foreign key, so a row outlives what it names. An import
keeps the rows although it replaces the users, so read an older row by its issuer and subject.

**Household (7)** — `chores`, `chores_log`, `tasks`, `task_categories`, `batteries`,
`battery_charge_cycles`, `equipment`. `equipment` references nothing and is referenced by
nothing, so it does not appear in the household diagram.

**Caches & infrastructure (8)** — `cache__products_average_price`,
`cache__products_last_purchased`, `cache__quantity_unit_conversions_resolved`, `files`,
`outbox`, `mqtt_product_entities`, `mqtt_published_entities`, `price_interpretation_reports`.

The three `cache__*` tables are maintained entirely by triggers, and are read by the views as if they were views themselves. `files` is database
file storage ([plan 01](plans/landed/01-file-storage.md)). The outbox holds stock booking
events for InfluxDB and label print requests. See the [integration event contracts](integration-events.md).

**Migration runner (7)** — `schema_objects`, `schema_image`, `schema_drift`, `schema_pins`,
`schema_post_commit_steps` and `schema_release` in `public`, and `role_binding` in the schema
`victual_auth`. Migration 0322
([ADR-0060](adr/0060-views-functions-and-triggers-have-one-source-file-each-applied-after-the-numbered-migrations.md)).
They record which views, functions and triggers `bin/victual-migrate` put in place, and with which
database roles. The application reads the first six and writes none of them.

**Private consumption (11)** — `consumption_recipes`, `consumption_recipe_lines`,
`consumption_recipe_shares`, `consumption_events`, `consumption_event_lines`,
`consumption_mappings`, `consumption_refill_settings`, `consumption_refill_fills`,
`consumption_refill_dates`, `consumption_refill_orders`, `consumption_refill_acks`. Migrations 0305, 0306 and 0307
([ADR-0040](adr/0040-consumption-recipes-are-private-rows-with-scoped-shares.md),
[ADR-0041](adr/0041-consumption-events-have-a-source-identity-and-explicit-reconciliation.md)).
A consumption recipe is an owned list of product quantities, separate from the food `recipes`
table. A share names a user and the rights they hold; it confers no permission, and
`trg_consumption_share_not_owner` keeps it from naming the owner. An event records one
consumption and links it to its stock transaction by `transaction_id`, because
`stock_log.recipe_id` is never set for these recipes. None of these tables is an exposed
entity. The importer clears all of them, since no supported source can carry them.

Migration 0306 ([issue 700](https://github.com/datagen24/victual/issues/700)) adds
`consumption_mappings` and extends the events and event lines instead of adding a second
ledger. A mapping is what one user approved for one `(source_system, medication_ref)`:

- a recipe or product target;
- the confirmed unit labels and an optional default quantity;
- a location rule (`fixed`, `single` or `explicit`) and `effective_from`.

`manual` cannot be a mapping source.

An event also stores the request fields it was booked from and the client's
`source_updated_at`. It stores the mapping it used, the local `occurred_date` and the event it
replaces. It stores `voided_at`, the source's removal record, the candidate locations of an
ambiguous source, a private stock refusal message and `linked_transaction_id`. `api_key_id`
is audit only: identity stays `(user, source_system, source_event_id)`. A line stores the
`used_date` it was booked under. Deleting a mapping removes its `voided` and `dismissed`
tombstones in the service; events that booked stock keep their rows.

Migration 0307 ([issue 701](https://github.com/datagen24/victual/issues/701),
[ADR-0042](adr/0042-refill-dates-are-calendar-dates-derived-from-recorded-fills.md)) adds the refill
records of a recipe. Every table references the recipe with `ON DELETE CASCADE`, so deleting a recipe
or its owner removes them.

- `consumption_refill_settings`: at most one row per recipe, holding the medication-specific rule
  (`days_before_end`, `fixed_interval` or `fraction_elapsed`, with one integer parameter) and the
  warning-lead override from 0 to 60 days. A fraction is an integer percent from 1 to 99.
- `consumption_refill_fills`: the fill history. `filled_on` is a `DATE` the person entered and
  `supplied_days` an optional integer from 1 to 730. A fill is never edited and never deleted by the
  application; a void adds `voided_at` and a reason, once. The current fill is the unvoided fill with
  the greatest `filled_on`, then the greatest id.
- `consumption_refill_dates`: an explicit reorder date for one fill, with the `ended_at` and
  `ended_reason` a newer fill, a void, a replacement or a clear sets. One live date exists per recipe,
  and an ended date is never revived.
- `consumption_refill_orders`: a request to the pharmacy, `open`, `received` or `cancelled`. One open
  order exists per recipe. A received order names the fill that closed it. An order adds no stock.
- `consumption_refill_acks`: one row per user, recipe, notice kind and reorder date.

Six trigger functions keep the invariants a check constraint cannot express. The fill history is
immutable apart from one void. A newer fill or a void ends the explicit date it supersedes. An
explicit date is not earlier than its fill, and a closed order stays closed. No table uses
`CURRENT_DATE` or a date default: "today" comes with the request. None is an exposed entity, and the
importer clears all five.

**Recipes & meal plan (5)** — `recipes`, `recipes_pos`, `recipes_nestings`, `meal_plan`,
`meal_plan_sections`. `recipes_nestings` names a recipe twice; the functions behind
`prevent_self_nested_recipes` and `prevent_infinite_nested_recipes` (four triggers, insert
and update each) are what keep it acyclic.

**Labels & printing (22)** — identity and templates: `labels`, `label_import_state`,
`label_templates`, `label_template_drafts`, `label_template_versions`, `label_assets`,
`label_media_profiles`, `label_captures`, `label_render_requests`, `label_artifacts`,
`label_idempotency_keys`; printing: `label_workers`, `label_drivers`,
`label_worker_capabilities`, `label_printers`, `label_printer_status`,
`label_worker_sessions`, `label_worker_credentials`, `print_jobs`, `print_attempts`,
`print_evidence`; history: `stock_label_retirements`. Plans [25](plans/25-label-infrastructure.md) and
[27](plans/landed/27-label-templates-and-rendering.md) own them, and
[ADR-0037](adr/0037-an-undo-of-a-whole-row-consumption-revives-the-stock-entry-label-it-retired.md)
owns the last.

**Extensibility (4)** — `userfields`, `userfield_values`, `userentities`, `userobjects`.
`userfields.entity` is a table name held as text and `userfield_values.object_id` is an id
held as text, so a userfield can attach to a row in any table without the schema recording
which. `userentities` and `userobjects` go further: they let an installation define an
entity the schema has never heard of.

## Keeping this current

The diagrams are generated, not hand-drawn. The entity lists, coordinates, and connector
routes are a Python spec in [`.devtools/diagrams/build.py`](../.devtools/diagrams/build.py);
see [its README](../.devtools/diagrams/README.md) for how to run it and what to check
afterwards.

Update them when a migration adds or removes a table, changes a reference column, or moves
a table between clusters — the table counts printed on the schema map and the ORM diagram
will be wrong otherwise. A migration that only adds a non-referencing column does not
require a redraw.
