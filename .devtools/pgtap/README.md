# pgTAP

Tier 2 (ADR-0025): SQL logic tested where it lives, in PostgreSQL, with
[pgTAP](https://pgtap.org/) run by `pg_prove`. pcov measures PHP lines and nothing else,
so this tier's measure is not a percentage: it is completeness, a named list of every
function and trigger the fork wrote, each paired with the test file that
exercises it.

```sh
.devtools/pgsql/run-tests.sh pgtap
```

against a database `run-tests.sh` migrates the way every other phase does, with the
`pgtap` extension installed into it first (`CREATE EXTENSION IF NOT EXISTS pgtap`).
Views are listed here too where they carry logic (recursive CTEs, the resolved views);
most views are already asked the differential phases' own question and are not repeated
here.

The [stock location constraint tests](017-stock-location-reference.sql) cover migration
0288's restrictive foreign key, nullable stock, unconstrained history, and import trigger
suppression against the full schema.

The [audit view-correction tests](018-audit-view-corrections.sql) cover migration 0289:
`stock_current`'s mixed-factor opened aggregate, `uihelper_stock_journal`'s deleted-location
history, and `chores_current`'s leap-day yearly anchor and undone-execution-filtered weekly
schedule (issues #501, #505, #497 and the weekly-schedule half of #506).

The [stock_edited_entries scaling tests](028-stock-edited-entries-scaling.sql) cover
migration 0302. The view's 0267 definition joined two aggregates of a materialised CTE, and
PostgreSQL planned that join as a nested loop that scanned the whole ledger once per origin
group. The price-cache triggers and `uihelper_product_details` read the view, so every
booking and every product details read cost time quadratic in `stock_log`.

On a fixture of about 3,500 rows the file compares the new definition with 0267's text,
kept verbatim as a temporary view, as a multiset.

The file also holds the view and the two cache refresh queries to a [scaling bound](#scaling-bounds): their executed work (rows produced
plus rows filtered out, times loops) may grow no faster than the fixture to the power 1.5
when the fixture is doubled. 0267's text grows with exponent 2.00 under the same measure,
and the file asserts that it exceeds the bound. A last assertion checks that
`trg_stock_log_INS()` and `rebuild_stock_log_cache_for_product()` run with `jit = off`,
which the same migration sets.

The [stock-entry label retirement event tests](029-stock-label-retirement-events.sql) cover
migration 0303 ([ADR-0037](../../docs/adr/0037-an-undo-of-a-whole-row-consumption-revives-the-stock-entry-label-it-retired.md)).
They check the event table's constraints and history guard, and the trigger on each retirement
path: whole-row consumption with and without context, a stale, forged, zero or malformed context,
an undone or mismatched booking, product deletion, a direct label update and a non-stock label. They
also check the legacy backfill and its rerun, invariants R1, R2, R5 and R6, and
`stock_amounts_equal()`. The revival is application code and is covered by
`tests/Pgsql/StockLabelRevivalTest.php`.

The [stock lineage tests](030-stock-lineage.sql) cover migration 0304
([ADR-0036](../../docs/adr/0036-stock-quantities-are-attributed-to-the-bookings-that-added-them.md)).
They check the two tables' constraints, the addition and delta helpers, the classification of
families E, X and U, a product-scoped and a full backfill and its rerun, the refusal of a
non-finite amount, invariants I1 to I3, and `trg_cascade_change_qu_id_stock`'s rescale of
contributions and allocations. The backfill over history written by the real pre-0304
`StockService` is `tests/Pgsql/StockLineageBackfillTest.php`.

The [unit-change ledger tests](034-audit1012-unit-change.sql) cover migration 0309 (issues #849,
#853, #866 and #868). They check that `quantity_unit_conversions.factor` refuses a negative, zero,
infinite or NaN value and that the unit-change trigger refuses a resolved factor that is not
positive and finite.

They also check that a unit change rescales a NULL-unit consumption mapping's
`quantity_factor` and the product's event lines, and leaves a mapping with its own unit alone. They
count `rebuild_stock_log_cache_for_product` calls (one per product per statement) and compare the
caches with the views after a bulk update, a product move and a delete. The last block runs 0304's
`stock_lineage_backfill` text, kept as a temporary function, and the new one on the same fixture.

The [conversion chain range tests](040-conversion-chain-range.sql) cover migration 0318 (issue #952).
They check `quantity_unit_conversion_factor_in_range()` at both ends of 2^-1022..2^1022. They also
check that the insert, update and delete triggers refuse, with SQLSTATE VQ952, a written factor
outside it, a chain that overflows, a chain that underflows to a subnormal, and a delete that lets a
longer out-of-range path win. The API's message for the refusal is PHP, in
`tests/Pgsql/ConversionChainRangeTest.php`.

The [managed schema privilege tests](043-managed-schema-privileges.sql) cover migration 0322
(issue #1157, ADR-0060). They read who owns and who may execute or read each view, function and
record of the migration runner, and what a function created from now on gets. Their database is
migrated by the role `deploy/postgres/roles.sql` makes, under names that are not the defaults.

The [authentication audit tests](048-auth-audit.sql) cover migration 0327 (plan 47,
[ADR-0067](../../docs/adr/0067-victual-signs-people-in-through-keycloak-and-links-accounts-explicitly.md)
decision 8): what a row has to say, that nobody changes one, and who may delete one and when.

The [transaction principal tests](045-principal-context.sql) and the
[principal privilege tests](046-principal-privileges.sql) cover migration 0324 (issue #1179,
[ADR-0063](../../docs/adr/0063-a-transactions-principal-is-established-once-through-gated-database-entry-points.md)
decision 12). The first covers what a transaction may do once it acts for a session, a key or nobody, and
the second what the application's login and an unrelated one may call or read.

The [integration event tests](047-integration-events.sql) cover migration 0326 (issue #1179, ADR-0063
decisions 6 and 12): each area's function records that area's events and no other's, and nobody but
the events owner writes an event any other way.

These three carry the line
`-- @runs-as: application`. `run-tests.sh` runs such a file as the application's own login, against a
database that [`fixtures/principal.sql`](fixtures/principal.sql) has filled and committed, because a
superuser passes every check they make. The `usercontext` phase runs them again through a
transaction-mode PgBouncer. Their fixtures stand in for writers and delegated tokens that
do not exist yet, and say so. What needs a second connection or the host's own rules is PHP, in
`tests/Pgsql/PrincipalTest.php` and `tests/Pgsql/PrincipalPgBouncerTest.php`.

[Migration 0332 tests](060-outbox-event-versions.sql) cover the registered stock and label
contracts, the backfill, print references and inserts by hosts that omit the version.

The [trace point tests](049-trace-points.sql) cover the two helpers of
[ADR-0062](../../docs/adr/0062-database-logic-is-traced-per-request-behind-an-operator-switch.md)
decision 3 and the trace points in the triggers of a stock booking (issue #1158). They run as the
application's own login too. They check that nothing is evaluated or written while tracing is off, and
that a booking leaves the same rows either way. The lines themselves are read in
`tests/Pgsql/TracePointsTest.php`, because pgTAP cannot see what a session logs.

The [error registry tests](domain-error-registry.sql) cover migration 0330. They check the shared
result type, the context and message for each refusal, and the mapping from an operation and
SQLSTATE to a fixed message. They install a second registry version alongside the first to check
that each version retains its own messages. The [privilege tests](domain-error-registry-access.sql)
run as the application login and check that it can read the registry but cannot change it.

The [barcode canonicalisation tests](041-barcode-canonicalize.sql) cover migration 0319 (issue #1104),
[ADR-0031](../../docs/adr/0031-barcode-identity-is-canonical-and-reserved.md) acceptance prerequisite 1. Nothing
calls the function yet. They check every GTIN width, hinted UPC-E for each row of plan 34's expansion table,
an unhinted 8-digit value staying GTIN-8, AIM identifiers and AI (01) element strings, check-digit failures
that are never opaque, malformed input, and the restricted-circulation reading of each pattern field. The
four- and five-digit verifiers are refused (prerequisite 2).

The [permission catalog tests](042-permission-catalog.sql) cover migration 0320 (issue #1111,
[ADR-0057](../../docs/adr/0057-permissions-are-per-resource-leaves-assigned-through-roles-groups-and-service-packages.md)
piece 1). They check the tree plan 42 gives, the household manager role and the open definition
reads. They rehearse the upgrade from 0319: the only differences are plan 42's two intentional
changes, Adult, Child and Guest keep every existing permission, and the assertion refuses the same
upgrade with an empty list.

The refusal cases check that an unlisted gain or loss raises SQLSTATE VP057
naming the account and each leaf, that the seed refuses a catalog leaf under the wrong parent, and
that a custom role holding the household manager's name is left alone.

The [group tests](group-permissions.sql) check the five leaves in plan 42 piece 11,
the upgrade comparison for users, roles and keys, and the permissions a member keeps
when a group or role is removed.

The [service tests](service-packages.sql) check the move from package version
zero to version one, the new management permission and key rotation. The
[principal tests](045-principal-context.sql) also exercise service credentials
and group grants under the application login.

The last block reads `pg_proc` for `IMMUTABLE`
and `PARALLEL SAFE`, and counts this transaction's table scans in `pg_stat_xact_user_tables` around a
sample of every kind of input. A control read of `products` shows that the counter moves.

The [resolved user settings tests](055-user-settings-resolved.sql) check per-user overrides,
synced defaults, stored NULL, and bounded reads when unrelated users and settings grow.
The host tests cover live configuration defaults and their types.

The [price reader tests](039-price-readers.sql) cover migration 0316 (issue #774, ADR-0045
option B): `stock_current.value_incomplete` and the overview's copy, and the accepted differences D1
to D4 in `products_price_history`, `products_average_price`, `products_last_purchased`,
`products_current_price`, `recipes_pos_resolved` and `recipes_resolved`. The routes are PHP, in
`tests/Pgsql/StockPriceSemanticsTest.php`.

The [legacy zero price tests](038-legacy-zero-price.sql) cover migration 0315 (issue #774,
ADR-0045 gate 1): the marker's constraints, `mark_legacy_zero_prices()` under both policies,
`stock_next_use` and its triggers carrying the marker, and `stock_splits` keeping a marked 0 apart
from a known 0. The write paths that copy it are PHP, in `tests/Pgsql/LegacyZeroPricePropagationTest.php`.

The [stock booking key tests](037-stock-booking-idempotency-keys.sql) cover migration 0314 (issue #775,
ADR-0046): one key per user, operation and key value, the five operations, the key and fingerprint
grammars, the nullable transaction id, the expiry and `stock_log.transaction_id` indexes, and the
cascade from a deleted user. The reservation, replay and race behaviour is PHP, in
`tests/Pgsql/StockBookingIdempotencyTest.php`.

The [chore consume flag tests](036-chores-consume-flag.sql) cover migration 0312 (issue #923).
`chores.consume_product_on_execution` accepts 0 and 1 and refuses any other value on insert and update,
the column stays `NOT NULL` (the check alone would let a NULL through), and the constraint cannot be added
over a chore that holds another value. The refusing preflight is a `DO` block that a pgTAP file cannot run;
`tests/Pgsql/ChoreConsumeFlagCheckTest.php` runs the migration over seeded offenders.

The [product removal label retirement tests](022-product-removal-label-retirement.sql) cover
migration 0295 (issue #558). Deleting a product whose stock entries carry a live label now
retires those labels with the product's own name, not null. `trg_cascade_product_removal`
retires them before deleting the stock rows, rather than after the product row (and
`retire_stock_entry_labels`' own product lookup) is gone. The same migration's foreign keys
on all six of `products`' upstream reference columns (`location_id`, `qu_id_purchase`,
`qu_id_stock`, `qu_id_consume`, `qu_id_price`, `product_group_id`; issue #552, D4) are covered
by `tests/Pgsql/ProductReferenceIntegrityTest.php` at the httpboot phase, the same shape
`tests/Pgsql/ReferenceRefusalTest.php` already uses for the other enforced foreign keys in
this tree, and by `DatabaseImporter::AssertProductReferences()`'s own import-time refusal,
covered by `tests/Pgsql/StockLocationImportTest.php`.

The [product group roll-up tests](020-product-group-rollup.sql) cover migration 0293
(issue #508, M8, ADR-0034): `product_groups_missing`'s member join now reaches every group
in an ancestor's subtree through `product_groups_resolved`, not only a product's own direct
group. This ports `.devtools/adr0034/fixtures.sql` and `.devtools/adr0034/rollup.sql` — the
ADR's acceptance experiment — into a permanent test rather than a disposable rolled-back
transaction.

Sixteen assertions cover a three-level tree, direct members together with descendants, an
empty group, and an unrelated branch. They also cover packaging parentage (not to be
confused with group nesting), opened-stock exclusion, and a child minimum that does not
enter its ancestor's calculation. The remaining cases cover inactive groups and products at
every level of the tree, including an inactive intermediate group whose active descendants
still count toward an active ancestor. Nine of the sixteen fail against the pre-0293
direct-membership view.

The [stock_log cache rebuild tests](019-stock-log-cache-rebuild.sql) cover migration 0292
(issue #588). `trg_stock_log_UPD` and `trg_stock_log_DEL` share
`rebuild_stock_log_cache_for_product()`, which recomputes
`cache__products_average_price`/`cache__products_last_purchased` from what the
`products_average_price`/`products_last_purchased` views currently return for one product.

That replaces two narrower shapes. UPD used to only ever upsert, leaving a stale cache row
once `StockService::UndoBooking()` undoes a product's only purchase. DEL's round-1 shape
only ever deleted, emptying the cache even when another booking of the same product was
still there. Four cases are covered: an UPDATE that empties the view for a product, an
UPDATE that moves a booking to a different `product_id`
(`StockService::MergeProducts()`'s shape), a DELETE that leaves another booking of the same
product, and a DELETE with the issue's own id/`product_id` coincidence.

CodeRabbit finding 4124417575 (Major): fixing the triggers repairs future writes only.
Migration 0292 also calls `reconcile_stock_log_cache()` once, reusing
`rebuild_stock_log_cache_for_product()` to repair corruption the old triggers already left
on an upgraded install. A fifth case in the same file covers a missing cache row and a
stale one.

## Scaling bounds

A scaling bound asserts that the work a hot view or function does grows no faster than
linearly with the data it reads. [Issue 1159](https://github.com/datagen24/victual/issues/1159)
made the bound a required test, and
[ADR-0059](../../docs/adr/0059-domain-logic-lives-in-postgresql-and-the-application-host-is-a-thin-layer.md)
decision 7 makes it a prerequisite of every unit that adds or changes a hot object.

The first bound was file 028. Before migration 0302, `stock_edited_entries` did work
quadratic in the whole ledger, and a purchase took 48 s at 19,416 `stock_log` rows. No test
noticed until the ledger grew.

### What hot means

A view or function is hot when both of these hold:

1. It runs on one of these paths: a stock booking (purchase, consume, open, transfer,
   inventory or edit), an undo, the product details read, the stock overview read, or a
   read that the MQTT state publication or the MCP server makes. A trigger function on a
   growth table runs on a booking, so it counts.
2. It reads a growth table, directly or through another view or function.

A growth table gains rows each time the household uses the application. Configuration and
catalogue tables do not count: products, locations, quantity units, users and permissions
grow with what a household owns, not with how long it has used the application.

Anything a hot object reads that itself reads a growth table is hot too. The completeness
check derives that part from the migrated schema, so a new view that `stock_current` reads
is hot whether or not anyone listed it.

### Growth tables

| Table | Gains rows on |
|---|---|
| `stock_log` | every booking |
| `stock` | every purchase and every split of an entry |
| `stock_entry_origins` | every partial open that splits an entry |
| `stock_booking_lots` | every booking (stock lineage, ADR-0036) |
| `stock_row_lots` | every new stock row (stock lineage, ADR-0036) |
| `chores_log` | every chore execution |
| `battery_charge_cycles` | every battery charge |
| `tasks` | every task; done tasks stay |

### Hot objects

The first column is the name the completeness check reads. Kinds: a view is bounded by
its plan, a function by the tuples it reads (see the next section).

| Name | Kind | Hot because | Scaling test |
|---|---|---|---|
| `insert_stock_addition` | function | Purchases check the location and insert a stock entry. | `scaling/022-stock-addition.sql` |
| `write_stock_transfer_destination` | function | Transfers check the destination and move a whole entry or insert the split portion. | `scaling/023-stock-transfer-destination.sql` |
| `write_stock_edit` | function | Stock entry edits check the location and update the entry. | `scaling/024-stock-edit.sql` |
| `insert_stock_at_default` | function | An opening or undo inserts stock at the product default. | `scaling/025-stock-default-location.sql` |
| `insert_preferred_stock_at_default` | function | A stock undo tries its recorded row id before retrying at the current product default. | `scaling/026-preferred-stock.sql` |
| `delete_location` | function | Location deletion checks current stock. | `scaling/013-delete-location.sql` |
| `stock_current` | view | stock overview, `GET /api/stock`, product details | `scaling/001-stock-ledger.sql` |
| `mqtt_state_earliest` | view | MQTT chore, battery and task schedules | `scaling/014-mqtt-state-earliest.sql` |
| `mqtt_state_products` | view | MQTT stock and per-product topics | `scaling/018-mqtt-publisher-facts.sql` |
| `mqtt_state_stock_dates` | view | MQTT due and expired product counts | `scaling/012-mqtt-state-due-counts.sql` |
| `mqtt_state_due_counts` | function | MQTT due and expired product counts | `scaling/012-mqtt-state-due-counts.sql` |
| `calendar_event_facts` | view | calendar page and iCal feed | `059-calendar-event-facts.sql` |
| `consumption_event_effective_state` | function | Consumption event reads, bookings and undo | `scaling/011-consumption-event-effective-state.sql` |
| `stock_missing_products` | view | `GET /api/stock/volatile`; the overview reads it | `scaling/001-stock-ledger.sql` |
| `uihelper_stock_current_overview` | view | stock overview page, MQTT stock state | `scaling/001-stock-ledger.sql` |
| `uihelper_product_details` | view | product details | `scaling/001-stock-ledger.sql` |
| `product_substitutions_resolved` | view | product details | `scaling/001-stock-ledger.sql` |
| `products_current_price` | view | `uihelper_product_details` and `recipes_pos_resolved` read it | `scaling/001-stock-ledger.sql` |
| `stock_average_product_shelf_life` | view | `uihelper_product_details` reads it | `scaling/001-stock-ledger.sql` |
| `stock_current_locations` | view | location-scoped bookings, product stock locations | `scaling/001-stock-ledger.sql` |
| `stock_next_use` | view | consume order, a product's stock entries | `scaling/001-stock-ledger.sql` |
| `products_average_price` | view | open; the `stock_log` triggers refresh its cache | `028-stock-edited-entries-scaling.sql`, `scaling/001-stock-ledger.sql` |
| `products_last_purchased` | view | the `stock_log` triggers refresh its cache | `028-stock-edited-entries-scaling.sql`, `scaling/001-stock-ledger.sql` |
| `products_price_history` | view | `products_last_purchased` reads it | `scaling/001-stock-ledger.sql` |
| `stock_edited_entries` | view | the price caches read it | `028-stock-edited-entries-scaling.sql`, `scaling/001-stock-ledger.sql` |
| `stock_booking_event_facts` | function | Stock booking and undo events | `scaling/017-stock-booking-event.sql` |
| `trg_stock_log_ins` | trigger function | every booking | `scaling/001-stock-ledger.sql` |
| `trg_stock_log_upd` | trigger function | every undo and edit | `scaling/001-stock-ledger.sql` |
| `trg_stock_log_del` | trigger function | a deleted booking | `scaling/001-stock-ledger.sql` |
| `rebuild_stock_log_cache_for_product` | function | the update and delete triggers call it | `scaling/001-stock-ledger.sql` |
| `trg_stock_next_use_ins` | trigger function | every purchase | `scaling/005-stock-booking-triggers.sql` |
| `trg_stock_next_use_upd` | trigger function | every partial consume, open and edit | `scaling/005-stock-booking-triggers.sql` |
| `trg_stock_next_use_del` | trigger function | every entry consumed whole | `scaling/005-stock-booking-triggers.sql` |
| `record_stock_label_retirement` | trigger function | every removed stock row with a label | `scaling/005-stock-booking-triggers.sql` |
| `recipes_resolved` | view | `GET /api/recipes/fulfillment` (MCP) | `scaling/002-recipes.sql` |
| `recipes_pos_resolved` | view | `recipes_resolved` reads it | `scaling/002-recipes.sql` |
| `recipes_missing_product_counts` | view | `recipes_resolved` reads it | `scaling/002-recipes.sql` |
| `products_current_substitutions` | view | `recipes_pos_resolved` reads it | `scaling/002-recipes.sql` |
| `products_volatile_status` | view | `recipes_pos_resolved` reads it | `scaling/002-recipes.sql` |
| `chores_current` | view | MQTT chore state | `scaling/003-chores-batteries-tasks.sql` |
| `chores_execution_average_frequency` | view | `chores_current` reads it | `scaling/003-chores-batteries-tasks.sql` |
| `chores_execution_timeline` | view | `chores_execution_average_frequency` reads it | `scaling/003-chores-batteries-tasks.sql` |
| `batteries_current` | view | MQTT battery state | `scaling/003-chores-batteries-tasks.sql` |
| `batteries_details` | view | `GET /api/batteries/{id}` | `053-batteries-details.sql` |
| `tasks_current` | view | MQTT task state | `scaling/003-chores-batteries-tasks.sql` |
| `tasks_current_resolved` | view | `GET /api/tasks`, task overview and calendar | `057-tasks-current-resolved.sql` |

`product_qu_factor` and `product_qu_factor_raw` read the conversion cache for consumption,
stock operations and shopping lists. The cache is catalog data.
[The point lookup bound](scaling/006-product-qu-factor.sql) measures one present key and one
absent key per function as unrelated cache rows grow. An absent key forces a sequential scan
to read the entire cache even when the query stops after its first match.

[Refill state checks](scaling/021-refill-states.sql) measure the work to list refill states
and filter acknowledged notices.

[Reorder date checks](scaling/019-refill-date.sql) measure the work to replace or clear a live date
as the date history grows.

[Refill order checks](scaling/016-refill-order.sql) measure the partial index lookup with and without
an open order as closed orders accumulate.

Views the paths read that are not on the list read no growth table: `products_resolved`,
`uihelper_shopping_list` (`shopping_list` is a working list, not a history), and the
permission views every request reads.

[MQTT flag checks](scaling/020-mqtt-orphaned-flags.sql) measure how much work the publisher
does to find flags for inactive or missing products as the catalogue grows.

[MQTT shopping list checks](scaling/018-mqtt-publisher-facts.sql) measure the ordered projection as
the working list grows.

The other triggers a stock booking or its undo fires read none either. Every booking runs them, so
`scaling/005-stock-booking-triggers.sql` bounds them too, with `labels` and `print_jobs` grown as well.

`victual_auth.holds` reads no growth table either, but a page can call it thirty times, so
`scaling/004-principal.sql` bounds it against the number of users and grants.

The recipe rights view reads recipes and shares.
`scaling/010-consumption-recipe-rights.sql` measures a list and a single-recipe read as both tables grow.

### How a bound is measured

[`lib/scaling.sql`](lib/scaling.sql) is the helper. A test file includes it with `\ir`,
registers one case per hot object with `pg_temp.scales_linearly(name, statement, ...)`,
and asserts them all with `SELECT * FROM pg_temp.scaling_results()`. For each case the
helper measures the statement, grows the data, measures again, and reports the exponent
`k` in work ~ size^`k`. The assertion is `k <= 1.5`. A linear plan gives about 1, an index
lookup about 0, and a plan that rescans the data once per row about 2.

The work counts rows, not time, so the bound does not depend on how fast the CI machine
is. There are two measures:

- `plan` counts every node of the executed plan: rows produced plus rows removed by a
  filter or join filter, times loops. This is 028's measure. It counts the rescans that
  made `stock_edited_entries` quadratic, which a plain sum of actual rows does not.
- `reads` counts tuples read from tables, sequentially or through an index, by everything
  the statement runs, from `pg_stat_xact_user_tables`. A plan does not show what a trigger
  or a PL/pgSQL function does, so functions use this measure. It does not count rescans
  of a CTE, which is why the views a function reads carry their own `plan` bound.

The default growth step, `pg_temp.double_stock_ledger()`, copies `stock`,
`stock_entry_origins` and `stock_log` once, as a later stretch of the same history: dates
move forward by the span the ledger covers, and every `stock_id`, `correlation_id` and
`transaction_id` gets a suffix, so an edit still pairs with its own `stock-edit-old`.
`pg_temp.double_rows()` does the same for a history table with no text keys, such as
`chores_log`. A case fails if its growth step did not grow the data by at least half, or
if the statement did no work at the starting size.

A negative control is a statement whose growth must exceed the bound, which shows that the
fixture is large enough for the bound to fail. In 028 it is 0267's text, and in
`scaling/001` it is a per-product self-join of `stock_log`.

The files in [`scaling/`](scaling/) run against a second database, `victual_pgtap_ledger`.
`run-tests.sh pgtap` migrates it and fills it with
[`ledger-generator.php`](../pgsql/ledger-generator.php), which books through
`StockService`, so the ledger has the shapes a household writes. The defaults (30
products, 365 days, about 2,500 `stock_log` rows) take about a minute;
`SUITE_PGTAP_LEDGER_PRODUCTS` and `SUITE_PGTAP_LEDGER_DAYS` change them.

The ledger is analyzed once, autovacuum is off for that database's tables, and the database is
vacuumed before each file.

Order matters. A growth step is rolled back, but its rows stay in the table files as dead
tuples until a vacuum, and no vacuum can run inside a test's transaction. The planner
sizes a table from its file, so a statement measured after a rolled-back growth step can
be planned for a table twice its size. `scaling_results()` therefore measures every case
at the starting size before it runs any growth step, and the runner vacuums between
files. Two growth steps over the same table belong in two files.

Statistics matter the same way. When autovacuum analyzes a table between two files, it
records statistics for rows that a file inserted and rolled back. Measured 2026-12-01 on
PostgreSQL 16.15: on a copy of `victual_pgtap` taken after autovacuum had processed it
following a full run, 028's `products_average_price` case reported an exponent of 1.62.
The per-row bound 028 had before issue 1159 failed on the same copy, for
`products_last_purchased`. On a freshly migrated database the two cases reported 1.00 and
1.19. `run-tests.sh` therefore turns autovacuum off on both pgTAP databases.

To reproduce, run `run-tests.sh pgtap` from a tree where autovacuum is still on, such as
`d997942`. Wait until `pg_stat_user_tables.last_autovacuum` is set for `stock_log` in
`victual_pgtap`, copy the database with `createdb -T victual_pgtap`, and run the current
028 against the copy with `pg_prove -v`.

The bound covers what its growth step grows. Doubling the stock ledger doubles each
product's history and the total, so it catches work quadratic in either. It does not grow
the catalogue: the recipe file holds 25 recipes at both sizes. A fixture that is too
small can hide a quadratic term behind a large linear one, which is what the negative
controls guard against.

To see every case's numbers, run one file verbosely against a ledger database:

```sh
.devtools/pgsql/run-tests.sh pgtap   # builds victual_pgtap_ledger
pg_prove -v -d victual_pgtap_ledger .devtools/pgtap/scaling/001-stock-ledger.sql
```

The second command measures a ledger that the first run's files have already grown and
rolled back. Run `VACUUM` against `victual_pgtap_ledger` first, as the runner does.

### New logic arrives with its bound

A pull request that adds a hot view or function, or changes one, adds or updates its
scaling case in the same pull request and keeps the hot list current. Each logic-migration
issue under ADR-0059 lists that case among its acceptance criteria, per decision 7. A bound
that fails is evidence about the change. Raising a case's `max_exponent` is a decision the
pull request states with its reason, not a way to make the check pass.

## The list

Migrations 0001-0255 are SQLite-only history that PostgreSQL never runs (it loads the
squashed baseline in `db/pgsql/baseline/` instead, per
[ADR-0004](../../docs/adr/0004-engine-specific-migrations.md) and
[ADR-0008](../../docs/adr/0008-postgresql-only-runtime-engine.md)), so they are out of
scope here the same way `check-migrations.php` treats them.

Since migration 0322 ([ADR-0060](../../docs/adr/0060-views-functions-and-triggers-have-one-source-file-each-applied-after-the-numbered-migrations.md))
each function and trigger has a file under `db/pgsql/schema/`, and the names come from there. A
function or trigger has a row below, or `check-pgtap-coverage.php` fails the build. The exception is
one whose file still says word for word what the baseline says: that is upstream's logic, ported.
Changing it brings it under the rule. Rows are keyed by name, and the Migration column of an object
that is new or changed since 0322 names the issue instead.

| Name | Kind | Migration | Test file |
|---|---|---|---|
| `retire_location_labels` | function + trigger | 0269, redefined 0296 | `010-locations-trigger-family.sql`, `023-label-retirement-cancels-jobs.sql` |
| `hierarchy_depth_limit` | function | 0273 | `010-locations-trigger-family.sql` |
| `trg_locations_check_parent` (trigger `check_location_parent`) | function + trigger | 0273 | `010-locations-trigger-family.sql` |
| `trg_locations_guard_children` (trigger `guard_location_children`) | function + trigger | 0273 | `010-locations-trigger-family.sql` |
| `label_current_import_epoch` | function | 0269 | `011-label-import-epoch.sql` |
| `trg_stock_next_use_INS` | function | 0275 | `012-stock-next-use-and-rescale.sql` |
| `trg_stock_next_use_UPD` | function | 0275 | `012-stock-next-use-and-rescale.sql` |
| `trg_cascade_change_qu_id_stock2` | function | 0275 | `012-stock-next-use-and-rescale.sql` |
| `trg_enfore_product_nesting_level` (trigger `enfore_product_nesting_level`) | function + trigger | 0277 | `013-product-nesting-guard.sql` |
| `trg_product_groups_check_parent` (trigger `check_product_group_parent`) | function + trigger | 0278 | `014-product-groups-trigger-family.sql` |
| `trg_product_groups_guard_children` (trigger `guard_product_group_children`) | function + trigger | 0278 | `014-product-groups-trigger-family.sql` |
| `trg_cascade_product_removal` | function | 0279, redefined 0295, redefined again 0296 | `015-product-removal-cascade.sql`, `022-product-removal-label-retirement.sql`, `023-label-retirement-cancels-jobs.sql` |
| `retire_product_labels` | function + trigger | 0283, redefined 0296 | `016-label-retirement-family.sql`, `023-label-retirement-cancels-jobs.sql` |
| `retire_stock_entry_labels` | function + trigger | 0283, redefined 0296 | `016-label-retirement-family.sql`, `023-label-retirement-cancels-jobs.sql` |
| `retire_recipe_labels` | function + trigger | 0283, redefined 0296 | `016-label-retirement-family.sql`, `023-label-retirement-cancels-jobs.sql` |
| `retire_chore_labels` | function + trigger | 0283, redefined 0296 | `016-label-retirement-family.sql`, `023-label-retirement-cancels-jobs.sql` |
| `retire_battery_labels` | function + trigger | 0283, redefined 0296 | `016-label-retirement-family.sql`, `023-label-retirement-cancels-jobs.sql` |
| `cancel_queued_label_jobs` | function | 0296 | `023-label-retirement-cancels-jobs.sql` |
| `victual_local_to_instant` | function | 0301 (in `services/Database/TimestampMigration.php`) | `027-timestamptz-conversion.sql` |
| `trg_default_start_date_when_empty_ins`, `trg_default_start_date_when_empty_upd` | function | baseline, redefined 0301 | `027-timestamptz-conversion.sql` |
| `stock_current` (opened aggregate, mixed conversion factors) | view | 0289 | `018-audit-view-corrections.sql` |
| `mqtt_state_orphaned_flags` | view | #1163 | `071-mqtt-orphaned-flags.sql`, `scaling/020-mqtt-orphaned-flags.sql` |
| `mqtt_cleanup_orphaned_flag` | function | #1163 | `087-mqtt-flag-cleanup.sql` |
| `mqtt_state_products` | view | #1163 | `069-mqtt-publisher-facts.sql`, `scaling/018-mqtt-publisher-facts.sql` |
| `mqtt_state_shopping_list` | view | #1163 | `069-mqtt-publisher-facts.sql`, `scaling/018-mqtt-publisher-facts.sql` |
| `mqtt_state_earliest` | view | #1163 | `066-mqtt-state-earliest.sql`, `scaling/014-mqtt-state-earliest.sql` |
| `mqtt_state_stock_dates` | view | #1163 | `063-mqtt-state-due-counts.sql`, `scaling/012-mqtt-state-due-counts.sql` |
| `mqtt_state_due_counts` | function | #1163 | `063-mqtt-state-due-counts.sql`, `scaling/012-mqtt-state-due-counts.sql` |
| `uihelper_stock_journal` (deleted-location history) | view | 0289 | `018-audit-view-corrections.sql` |
| `chores_current` (yearly leap-day anchor, weekly undone filter) | view | 0289 | `018-audit-view-corrections.sql` |
| `chores_details` | view | #1164 | `058-chores-details.sql` |
| `rebuild_stock_log_cache_for_product` | function | 0292 | `019-stock-log-cache-rebuild.sql` |
| `reconcile_stock_log_cache` | function | 0292 | `019-stock-log-cache-rebuild.sql` |
| `trg_stock_log_INS` (runs with `jit = off`) | function | baseline, altered 0302 | `028-stock-edited-entries-scaling.sql`, `scaling/001-stock-ledger.sql` |
| `trg_stock_log_UPD` (trigger `stock_log_UPD`) | function + trigger | 0292, statement-level 0309 | `019-stock-log-cache-rebuild.sql`, `034-audit1012-unit-change.sql` |
| `trg_stock_log_DEL` (trigger `stock_log_DEL`) | function + trigger | 0292, statement-level 0309 | `019-stock-log-cache-rebuild.sql`, `034-audit1012-unit-change.sql` |
| `product_groups_missing` (member join rolled up through `product_groups_resolved`) | view | 0293 | `020-product-group-rollup.sql` |
| `trg_cascade_change_qu_id_stock` | function | 0294, redefined 0304 and 0309 | `021-cascade-qu-id-stock.sql`, `030-stock-lineage.sql`, `034-audit1012-unit-change.sql` |
| `quantity_unit_conversions_factor_positive` | check constraint | 0309 | `034-audit1012-unit-change.sql` |
| `stock_amount_non_negative_check` | check constraint | 0297 | `024-stock-amount-non-negative.sql` |
| `stock_current` (unconvertible/non-positive-factor sub product excluded from `amount_aggregated`, `amount_opened_aggregated`, `amount_measured`) | view | 0298 | `025-unconvertible-subproduct-aggregation.sql` |
| `products_current_substitutions` (unconvertible/non-positive-factor sub product excluded) | view | 0300 | `026-recipe-substitution-units.sql` |
| `stock_edited_entries` (linear in `stock_log`, same rows as 0267) | view | 0302 | `028-stock-edited-entries-scaling.sql` |
| `stock_amounts_equal` | function | 0303 | `029-stock-label-retirement-events.sql` |
| `record_stock_label_retirement` | function + trigger | 0303 | `029-stock-label-retirement-events.sql` |
| `guard_stock_label_retirement_history` | function + trigger | 0303 | `029-stock-label-retirement-events.sql` |
| `backfill_legacy_stock_label_retirements` | function | 0303 | `029-stock-label-retirement-events.sql` |
| `stock_label_retirements_incomplete` | function | 0303 | `029-stock-label-retirement-events.sql` |
| `stock_log_is_addition` | function | 0304 | `030-stock-lineage.sql` |
| `stock_log_lineage_delta` | function | 0304 | `030-stock-lineage.sql` |
| `stock_lineage_families` | function | 0304 | `030-stock-lineage.sql` |
| `stock_lineage_backfill` | function | 0304, redefined 0309 | `030-stock-lineage.sql`, `034-audit1012-unit-change.sql` |
| `stock_lineage_violations` | function | 0304 | `030-stock-lineage.sql` |
| `replace_refill_date` | function | #1181 | `070-refill-date.sql`, `scaling/019-refill-date.sql` |
| `record_refill_order` | function | #1181 | `067-refill-order.sql`, `scaling/016-refill-order.sql` |
| `refill_states` | function | #1162 | `072-refill-states.sql`, `scaling/021-refill-states.sql` |
| `refill_estimate` | function | #1162 | `065-refill-estimate.sql`, `scaling/015-refill-calendar.sql` |
| `refill_status` | function | #1162 | `065-refill-estimate.sql`, `scaling/015-refill-calendar.sql` |
| `consumption_event_effective_state` | function | Managed file, events from 0305 | `062-consumption-event-effective-state.sql`, `scaling/011-consumption-event-effective-state.sql` |
| `consumption_recipe_rights` | view | Managed file, tables from 0305 | `056-consumption-recipe-rights.sql`, `scaling/010-consumption-recipe-rights.sql` |
| `trg_consumption_share_not_owner` (trigger `consumption_share_not_owner`) | function + trigger | 0305 | `031-consumption-recipes.sql` |
| `trg_consumption_owner_not_sharee` (trigger `consumption_owner_not_sharee`) | function + trigger | 0305 | `031-consumption-recipes.sql` |
| `trg_consumption_refill_fill_immutable` (trigger `consumption_refill_fill_immutable`) | function + trigger | 0307 | `033-consumption-refill.sql` |
| `trg_consumption_refill_fill_supersedes_dates` (trigger `consumption_refill_fill_supersedes_dates`) | function + trigger | 0307 | `033-consumption-refill.sql` |
| `trg_consumption_refill_void_ends_dates` (trigger `consumption_refill_void_ends_dates`) | function + trigger | 0307 | `033-consumption-refill.sql` |
| `trg_consumption_refill_date_not_before_fill` (trigger `consumption_refill_date_not_before_fill`) | function + trigger | 0307 | `033-consumption-refill.sql` |
| `trg_consumption_refill_date_ends_once` (trigger `consumption_refill_date_ends_once`) | function + trigger | 0307 | `033-consumption-refill.sql` |
| `trg_consumption_refill_order_closed_final` (trigger `consumption_refill_order_closed_final`) | function + trigger | 0307 | `033-consumption-refill.sql` |
| `trg_consumption_event_transaction_roles` (trigger `consumption_event_transaction_roles`) | function + trigger | 0310 | `035-consumption-event-transaction-roles.sql` |
| `chores_consume_product_on_execution_check` | check constraint | 0312 | `036-chores-consume-flag.sql` |
| `write_storage_class_temperatures` | function | #1181 | `077-storage-class-temperatures.sql` |
| `update_product_numbers` | function | #1181 | `078-product-numbers.sql` |
| `create_product_with_numbers` | function | #1181 | `080-product-creation.sql` |
| `assert_product_nesting_level` | function | #1181 | `013-product-nesting-guard.sql`, `078-product-numbers.sql` |
| `update_conversion_factor`, `update_conversion_fields`, `move_quantity_unit_conversion`, `apply_conversion_edit`, `lock_conversion_write_paths` | functions | #1181 | `081-conversion-factor.sql` |
| `assert_conversion_update_unique`, `trg_qu_conversions_custom_constraint_UPD` (trigger `qu_conversions_custom_constraint_UPD`) | function + trigger | #1181 | `081-conversion-factor.sql` |
| `apply_barcode_conversion_defaults` | function | #1181, ADR-0072 | `086-barcode-defaults.sql` |
| `products_default_qu_conversions_ins`, `products_default_qu_conversions_deferred`, `products_ins`, `products_ins_deferred` | triggers | #1181, ADR-0072 | `085-barcode-product-trigger-timing.sql` |
| `lock_conversion_creation_paths`, `barcode_defaults_fit`, `resolve_conversion_with_defaults`, `trg_products_default_qu_conversions_ins` | functions | #1181 | `082-conversion-create.sql` |
| `create_quantity_unit_conversion`, `conversion_create_refusal`, `check_conversion_ranges`, `conversion_insert_units` | functions | #1181 | `082-conversion-create.sql` |
| `resolve_conversion_change`, `check_conversion_change`, `resolve_conversion_graph`, `resolve_quantity_unit_conversions`, `quantity_unit_conversions_resolved` | functions and view | #1181 | `083-conversion-projection.sql` |
| `lock_conversion_insert_paths`, `assert_conversion_insert_unique`, `trg_qu_conversions_custom_constraint_INS` (trigger `qu_conversions_custom_constraint_INS`) | function + trigger | #1181 | `082-conversion-create.sql` |
| `stock_booking_event_facts` | function | #1171 | `068-stock-booking-event.sql`, `scaling/017-stock-booking-event.sql` |
| `stock_booking_idempotency_keys` primary key and checks, `stock_log_transaction_id_idx` | table, constraints, indexes | 0314 | `037-stock-booking-idempotency-keys.sql` |
| `mark_legacy_zero_prices` | function | 0315 | `038-legacy-zero-price.sql` |
| `trg_stock_next_use_INS`, `trg_stock_next_use_UPD` (carry `legacy_zero_price`) | function | redefined 0315 | `038-legacy-zero-price.sql` |
| `quantity_unit_conversion_factor_in_range` | function | 0318 | `040-conversion-chain-range.sql` |
| `product_qu_factor` | function | managed file | `050-product-qu-factor.sql`, `scaling/006-product-qu-factor.sql` |
| `product_qu_factor_raw` | function | managed file | `061-product-qu-factor-raw.sql`, `scaling/006-product-qu-factor.sql` |
| `insert_stock_addition` | function | #1181 | `073-stock-addition.sql`, `scaling/022-stock-addition.sql` |
| `write_stock_transfer_destination` | function | #1181 | `074-stock-transfer-destination.sql`, `scaling/023-stock-transfer-destination.sql` |
| `write_stock_edit` | function | #1181 | `075-stock-edit.sql`, `scaling/024-stock-edit.sql` |
| `insert_stock_at_default` | function | #1181 | `076-stock-default-location.sql`, `scaling/025-stock-default-location.sql` |
| `insert_preferred_stock_at_default` | function | #1181 | `079-preferred-stock.sql`, `scaling/026-preferred-stock.sql` |
| `delete_location` | function | managed file | `064-delete-location.sql`, `scaling/013-delete-location.sql` |
| `raise_quantity_unit_conversion_out_of_range` | function | 0318 | `040-conversion-chain-range.sql` |
| `delete_quantity_unit_conversion`, `conversion_range_refusal`, `lock_conversion_delete_paths` | function | #1181 | `084-conversion-delete.sql` |
| `refresh_conversion_paths` | function | #1181 | `040-conversion-chain-range.sql` |
| `refresh_quantity_unit_conversion_cache` | function | 0318 | `040-conversion-chain-range.sql` |
| `trg_quantity_unit_conversions_UPD` | function | #1181 | `040-conversion-chain-range.sql`, `082-conversion-create.sql` |
| `trg_quantity_unit_conversions_INS`, `trg_quantity_unit_conversions_DEL` (refuse an out-of-range factor) | function | redefined 0318 | `040-conversion-chain-range.sql` |
| `victual_barcode_canonicalize` | function | 0319 | `041-barcode-canonicalize.sql` |
| `victual_gs1_check_digit` | function | 0319 | `041-barcode-canonicalize.sql` |
| `permission_catalog_leaves` | function | 0320 | `042-permission-catalog.sql` |
| `permission_catalog_gates` | function | 0320 | `042-permission-catalog.sql` |
| `permission_catalog_intentional_changes` | function | 0320 | `042-permission-catalog.sql` |
| `permission_catalog_seed` | function | 0320 | `042-permission-catalog.sql` |
| `permission_principal_sets` | function | 0320 | `042-permission-catalog.sql` |
| `permission_snapshot_record` | function | 0320 | `042-permission-catalog.sql` |
| `permission_upgrade_differences` | function | 0320 | `042-permission-catalog.sql` |
| `permission_upgrade_assert` | function | 0320 | `042-permission-catalog.sql` |
| `permission_group_seed` | function | 0333, issue #1111 | `group-permissions.sql` |
| `user_roles_resolved`, `user_permissions_resolved`, `uihelper_user_permissions` | views | 0333, issue #1111 | `group-permissions.sql` |
| `user_groups`, `group_members`, `group_roles` | tables | 0333 | `group-permissions.sql` |
| `victual_auth.record` | function | managed file, tables 0324 | `045-principal-context.sql`, `046-principal-privileges.sql` |
| `victual_auth.establish_session` | function | managed file, tables 0324 | `045-principal-context.sql`, `046-principal-privileges.sql` |
| `victual_auth.establish_token`, `victual_auth.oauth_scope_permissions`, `oauth_clients.registration_active` | function, table and column | 0338, issue #1445 | `045-principal-context.sql`, `046-principal-privileges.sql` |
| `victual_auth.establish_api_key` | function | managed file, tables 0324 | `045-principal-context.sql`, `046-principal-privileges.sql` |
| `permission_service_seed`, `service_account_seed` | functions | 0334, issue #1111 | `service-packages.sql` |
| `victual_auth.establish_service`, `victual_auth.add_package_version` | functions | 0334, issue #1111 | `045-principal-context.sql`, `046-principal-privileges.sql` |
| `trg_delete_calendar_keys` (trigger `delete_calendar_keys`) | function + trigger | 0334, issue #1111 | `service-packages.sql` |
| `victual_auth.pin_service_key` (trigger `pin_service_key`) | function + trigger | 0334, issue #1111 | `service-packages.sql`, `045-principal-context.sql` |
| `users` agent account constraints | table | 0335, issue #1111 | `agent-accounts.sql` |
| `api_keys.scoped`, `api_key_permissions`, `api_key_permissions_resolved` | tables and view | 0336, issue #1391 | `key-permissions.sql`, `045-principal-context.sql` |
| `mqtt_published_entities` and its identity sequence | publisher privileges | 0337, issue #1163 | `043-managed-schema-privileges.sql` |
| `victual_auth.current_principal` | function | managed file, tables 0324 | `045-principal-context.sql`, `046-principal-privileges.sql` |
| `victual_auth.user_leaves` | function | managed file, tables 0324 | `045-principal-context.sql`, `046-principal-privileges.sql` |
| `victual_auth.effective_leaves` | function | managed file, tables 0324 | `045-principal-context.sql`, `046-principal-privileges.sql` |
| `victual_auth.holds` | function | managed file, tables 0324 | `045-principal-context.sql`, `046-principal-privileges.sql`, `scaling/004-principal.sql` |
| `victual_auth.require_write` | function | managed file, tables 0324 | `045-principal-context.sql`, `046-principal-privileges.sql` |
| `victual_tracing` | function | managed file | `049-trace-points.sql` |
| `victual_trace` | function | managed file | `049-trace-points.sql` |
| `trg_prevent_adding_no_own_stock_products_to_stock` | function | baseline, trace point added in its managed file | `049-trace-points.sql` |
| `trg_set_products_default_location_if_empty_stock` | function | baseline, trace point added in its managed file | `049-trace-points.sql` |
| `trg_set_products_default_location_if_empty_stock_log` | function | baseline, trace point added in its managed file | `049-trace-points.sql` |
| `trg_stock_next_use_DEL` | function | baseline, trace point added in its managed file | `049-trace-points.sql` |
| `victual_auth.sweep` | function | managed file, tables 0324 | `045-principal-context.sql`, `046-principal-privileges.sql` |
| `user_identities`, `oauth_clients` (with `oauth_clients_live_slot_idx`), `oauth_grants`, `oauth_signing_keys` constraints | tables, constraints, index | 0325 | `044-oauth-tables.sql` |
| `oauth_link_requests` constraints | table, constraints | 0328 | `044-oauth-tables.sql` |
| `oauth_sessions` (with `oauth_sessions_identity_idx`) and `oauth_login_settings` constraints | tables, constraints, index | 0331 | `044-oauth-tables.sql` |
| `version_legacy_outbox_event` (trigger `outbox_version_legacy_event`) | function and trigger | managed files, migration 0332 | `060-outbox-event-versions.sql` |
| `record_integration_event_core` | function | managed file, tables 0326 | `047-integration-events.sql` |
| `record_auth_event` | function | managed file, tables 0326 | `047-integration-events.sql` |
| `record_access_event` | function | managed file, tables 0326 | `047-integration-events.sql` |
| `record_stock_event` | function | managed file, tables 0326 | `047-integration-events.sql` |
| `record_household_event` | function | managed file, tables 0326 | `047-integration-events.sql` |
| `record_catalog_event` | function | managed file, tables 0326 | `047-integration-events.sql` |
| `record_labels_event` | function | managed file, tables 0326 | `047-integration-events.sql` |
| `victual_auth.auth_audit` constraints and privileges | table, constraints | 0327 | `048-auth-audit.sql` |
| `guard_auth_audit` | function + trigger | managed files, table 0327 | `048-auth-audit.sql` |
| `victual_auth.purge_auth_audit` | function | managed file, table 0327 | `048-auth-audit.sql` |
| `stock_spendings` | function | #1165 | `052-stock-spendings.sql` |

## Completeness

Every function and trigger the fork wrote has a row above, and `check-pgtap-coverage.php` passes against this tree. The sixteen
names ADR-0025 spike 4 left as future work (issue 192's ratchet-then-gate shape) are
covered by files `011` through `016`.

Files `011` through `016` were ported the same way spike 4's own file was: a fully
migrated database, no reduced fixture, and at least one assertion that fails when the
behaviour it names is reverted.

Files `012` and `013` in particular reproduce the exact defects their migrations fixed
rather than merely asserting the migration's own comment. File `012` tests an `UPDATE`
through `stock_next_use` that silently wrote nothing before migration 0275; file `013`
tests a nesting check that only ever inspected one direction before migration 0277.
`check-pgtap-coverage.php` is wired into `run-tests.sh`'s `pgtap` phase as a hard gate
(see "Running the checker directly" below) now that the list has nothing left unnamed.

File `018` covers three views migration 0289 recreates, not a function or trigger. That is
why `check-pgtap-coverage.php` does not require it: that check reads functions and
triggers, not views. It is listed here anyway, per this
file's own rule above that a view carrying logic is listed "where it carries logic". Each of
the three cases qualifies: a view whose own SQL previously produced a wrong value or an
uncatchable error for a real input, not merely a projection of other tables.

File `020` is the same shape, for migration 0293's `product_groups_missing`
(issue #508, ADR-0034): the roll-up join is logic a plain projection would not need. The
view previously produced a wrong shortfall for a real, reachable input (any nested
product-group tree) - reporting an ancestor group as short by its whole minimum while a
descendant group held enough stock to satisfy it.

The [cascade qu_id_stock tests](021-cascade-qu-id-stock.sql) cover migration 0294 (issues
#543 and #546, #487 remediation). `trg_cascade_change_qu_id_stock` now also rescales
`product_location_min_stock.min_stock_amount` and `products.min_stock_amount` by the same
conversion factor as every other per-product amount it already converts (#543). It also
refuses the qu_id_stock change outright, before any row is touched, when the resolved
factor is not 1 and the product has a live measured open container in `stock` (#546),
mirroring the refusal `StockService::MergeProducts()` already applies to the analogous
merge case (commit 791389623f).

The guard deliberately does not also check `stock_log` for a live (`undone = 0`) measured
consume booking with no live `stock` row - the shape left behind once a whole measured
container is fully consumed. An earlier round of this migration did, and that over-refused:
such a booking is permanent history nothing ever clears, so it locked the product's stock
unit forever. That booking's own undo is already refused truthfully by `UndoBooking()`'s own
guard (PR #598). That refusal fires if and when the booking is ever undone, which is where
this protection belongs.

Seven assertions cover both minimum rescales together with `product_location_missing`'s
correctly converted shortfall, and the live-`stock` refusal (with the row left untouched).
They also cover a qu_id_stock change succeeding despite a live ledger-only measured booking,
and a negative control confirming an ordinary, unmeasured product still rescales exactly as
it did before this migration.

The [label retirement job cancellation tests](023-label-retirement-cancels-jobs.sql) cover
migration 0296 (issue #516, M16, #487 remediation, maintainer decision D2). Every label
retirement trigger now calls `cancel_queued_label_jobs()` after it retires a label. A queued,
unclaimed `print_jobs` row for that label is cancelled (`cancelled_at`/`cancelled_reason`
set) and its `outbox` row is dead-lettered. The print-job monitor then shows an accurate
final state, instead of a job stuck behind a label that can never be printed again. A job
already claimed (`current_attempt_id` set) is left exactly as it was — D2's "leave running
jobs untouched". So is a job already in a terminal state (`outcome` set), or already
cancelled.

Fourteen assertions cover:

- a queued job cancelled by a direct product delete (`retire_product_labels`);
- the cancelled job's outbox row dead-lettered;
- a claimed job (`current_attempt_id` set) on the same label surviving retirement untouched;
- the claimed job's outbox row left undelivered and undead-lettered too;
- the label itself still retiring even though one of its jobs could not be cancelled;
- a job with a `printed` outcome already set surviving retirement with that outcome
  unchanged;
- a queued job cancelled by a direct `DELETE FROM stock` (`retire_stock_entry_labels`);
- a queued job cancelled by a single product delete that cascades, via
  `trg_cascade_product_removal`, to the first of two stock entries it held, each carrying
  its own labelled job;
- the second of those two jobs cancelled as well, not only the first the join touches;
- a job already cancelled (by an operator, through `LabelOperationsService::Cancel()`)
  keeping its own original `cancelled_reason` rather than having retirement overwrite it;
- a job already `dead_lettered` surviving retirement with that outcome unchanged, the same
  as the already-`printed` case above; and
- a queued job cancelled by each of the three single-row retirement triggers case 1 does not
  already cover: `retire_recipe_labels`, `retire_chore_labels`, `retire_battery_labels`.

Several more tests cover concurrent cases a single-connection pgTAP script cannot drive.
`tests/Pgsql/LabelRetirementCancelsClaimedJobRaceTest.php`: a job claimed by one connection
while a second connection concurrently retires its label must not be cancelled by that
retirement. `tests/Pgsql/LabelRetirementRacesReprintTest.php`: a reprint racing a retirement
of the same label must not commit a new queued job after that retirement's own cancellation
has already run. `LabelOperationsService::AssertLabelLive()` (called by `Reprint()`,
`PromotePreview()`, and now `RevisedPrint()` too) takes a `FOR SHARE` lock on the label's row
for exactly this reason. All are proven with two real PostgreSQL connections and a row lock,
not with timing.

Getting that lock's *order* right relative to every other lock the same call takes turned out
to need its own tests.

`tests/Pgsql/LabelRevisedPrintNeverDeadlocksWithRetirementTest.php` and `tests/Pgsql/
LabelReprintNeverDeadlocksWithRetirementTest.php` each prove a genuine PostgreSQL deadlock
(SQLSTATE 40P01) is impossible between a concurrent `RevisedPrint()`/`Reprint()` and a
retirement of the same label. `RevisedPrint()` locks the target entity row
(`LabelIdentityService::Issue()`'s own `FOR UPDATE`) before the label. `Reprint()` has no
entity row of its own; it locks the label before its source `print_jobs` row instead. Both
orders match what a retirement itself locks first.

`tests/Pgsql/LabelRevisedPrintCascadeCancelsStockEntryJobTest.php` covers the specific path
that motivated getting this right. `trg_cascade_product_removal` (migrations/0296.pgsql.sql)
retires a deleted product's stock-entry labels. It now locks every affected `stock` row
(`PERFORM ... FOR UPDATE`) before touching `labels` - the same entity-before-labels order as
every other retirement site. So a concurrent `RevisedPrint('stock_entry', ...)` can never
read a label as live and queue a job after the retirement's own cancellation has already run
past it.

`tests/Pgsql/LabelJobLifecycleTest.php::testRetiredLabelJobWithAFailedAttemptAndReauthorizationIsNeverReclaimed()`
covers a case `cancel_queued_label_jobs()` deliberately does not reach: a job attempted once,
reported failed, and re-authorized for another attempt still carries a non-null
`current_attempt_id` (pointing at the ended first attempt), so retirement's cancellation
skips it. `PrintAttemptService::Claim()`'s own retired-label exclusion is the only thing
that still stops it from being reclaimed once its label retires.

The [stock amount non-negative tests](024-stock-amount-non-negative.sql) cover migration
0297 (issue #492, H3, ADR-0032 acceptance gate 6). `stock_amount_non_negative_check` is a
database-level `amount >= 0` CHECK constraint on `stock`. It backs up the negative-amount
refusal `StockService`'s entry points already apply in PHP (commit 2039d5947).

Six assertions cover a positive insert, a legitimate zero insert (the empty-vessel case
`WeighLocation()` writes), a negative insert refused with SQLSTATE 23514, a negative update
refused the same way with the row left unchanged, and the constraint's validated,
non-deferrable shape. This is a constraint, not a function or trigger, so
`check-pgtap-coverage.php` does not require it - listed here anyway per this file's own
rule for logic-carrying schema objects, the same reason file 017 lists migration 0288's
foreign key.

The [unconvertible sub-product aggregation tests](025-unconvertible-subproduct-aggregation.sql)
cover migration 0298 (issue #622, #487 remediation). `stock_current`'s `amount_aggregated`,
`amount_opened_aggregated` and `amount_measured` each rolled a sub product's stock into its
parent by `COALESCE(qucr.factor, 1.0)`, which only falls back on a NULL `qucr.factor` - a
missing conversion. A resolved factor, positive or not, was never NULL. It was multiplied
in as-is instead: a negative factor subtracted from the aggregate rather than being
excluded. A resolved factor of exactly 0 already contributed nothing on its own arithmetic,
not the fallback (`quantity_unit_conversions_INS`'s inverse-row computation cannot store 0
there in the first place).

That is #553's own defect (maintainer decision D4, fixed on the write side by
`StockService::SubstitutionAwareProductIdWhereClause()`, PR #621) on the read side. An
unconvertible sub product was counted 1:1. A sub product whose only resolved conversion had
a non-positive factor was multiplied into the aggregate by that factor. Neither should
contribute anything.

Five assertions cover the fix:

- `amount_aggregated` with a mix of one convertible, one unconvertible and one
  negative-factor sub product, together with the parent's own stock - which must still
  count at factor 1, since it has no cache entry to resolve either, and the fix must not
  zero it out.
- The same exclusion applied to `amount_opened_aggregated`.
- The same exclusion applied to `amount_measured`, where an unconvertible sub product's
  own, unrelated measurement conversion resolves fine and must still be excluded by the
  missing parent-rollup conversion.
- A negative control: an ordinary single-conversion sub product still aggregates exactly
  as before.
- A negative control: a standalone product with no sub products of its own is unaffected.

The [recipe substitution unit tests](026-recipe-substitution-units.sql) cover migration
0300 (issue #629, #487 remediation). `products_current_substitutions` now only ever
chooses a sub product as `product_id_effective` when a resolved, positive quantity-unit
conversion exists from the parent's own stock unit to its own. This is the same
admissibility rule `StockService::SubstitutionAwareProductIdWhereClause()` applies on the
consume side (maintainer decision D4, issue #553).

Eleven assertions cover both of D4's exclusion cases - no resolved conversion at all, and
one whose only resolved conversion has a negative factor. They check that
`recipes_pos_resolved`'s `costs`, `calories`, `stock_amount`, `need_fulfilled` and
`missing_amount` all agree once the unconvertible candidate is excluded, rather than
counted 1:1. This ports the pattern PR #628 (migrations/0298.pgsql.sql, issue #622)
already applied to `stock_current`'s own rollup, to the recipe side of the same
parent/sub-product hierarchy.

## Running the checker directly

```sh
php .devtools/pgtap/check-pgtap-coverage.php
php .devtools/pgtap/check-pgtap-coverage.php --database=victual_pgtap
```

Reads this file's tables, `db/pgsql/schema/`, and the migrations between the baseline and the
cut-over at 0322. It fails naming any function or trigger of the fork's that "The list" does not name, and any hot object
whose row names no test file, or a file without a `pg_temp.scales_linearly()` case for it.

With `--database` it also reads the migrated schema through the `PG*` environment
variables. It follows what each hot object and each trigger function on a growth table
reads, and fails naming any view or function on that path that reads a growth table and is
not on the hot list. It also fails on a listed object that is not hot by the definition
above. `run-tests.sh pgtap` passes `--database`.
