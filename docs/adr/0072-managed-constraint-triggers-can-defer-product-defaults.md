# ADR-0072: Managed constraint triggers can defer product defaults

- **Status:** **Accepted 2027-01-01**
- **Decider:** datagen24
- **Recorded:** 2027-01-01 against `master` at `d55b6990`
- **Referenced by:** [issue 1181](https://github.com/datagen24/victual/issues/1181) under [issue 1173](https://github.com/datagen24/victual/issues/1173)
- **Relationship:** Supersedes the trigger file format in decision 1 of [ADR-0060](0060-views-functions-and-triggers-have-one-source-file-each-applied-after-the-numbered-migrations.md) only where a managed trigger needs deferral.

## Context

When a barcode lookup adds a product, the product insert claims the name, assigns
the ID and checks the unit references. An [after-insert trigger](../../db/pgsql/schema/functions/trg_products_default_qu_conversions_ins.sql)
then creates missing conversions for purchase, consumption and price, in that
order. A [second trigger](../../db/pgsql/schema/functions/trg_products_ins.sql)
rebuilds the product's conversion cache.

A default can put a chain outside the allowed range. The API should return the
first refusal, including the product ID and unit names when available. PostgreSQL
ignores the return value of an after-row trigger. The current host extracts the
message from an exception and loses the detail on a French server.
[ADR-0059 decision 2](0059-domain-logic-lives-in-postgresql-and-the-application-host-is-a-thin-layer.md)
requires a structured validation result before writing the conversion. It reserves
exceptions for integrity checks and unexpected failures.

Moving conversion locks ahead of the product insert reverses the order in which
the lookup acquires the name and the graph. Inserting the stock unit in place of
all the other units postpones three foreign-key checks. It also builds a temporary
cache. An occupied cache ID after a restore could then mask the first refusal.

## Decision

Allow a managed trigger file to begin with `CREATE CONSTRAINT TRIGGER` for an
`AFTER INSERT` trigger on an ordinary table. Require `DEFERRABLE INITIALLY IMMEDIATE`
and `FOR EACH ROW`. Keep ordinary triggers on `CREATE OR REPLACE TRIGGER`.
The first use is the pair of triggers for barcode product defaults and their
cache. Acceptance changes no application behavior by itself.

### Installing a definition

Keep one definition and its optional comment in
`db/pgsql/schema/triggers/<table>/<trigger>.sql`. Both forms use the existing
`trigger:<table>/<trigger>` key. The checker must match the table and trigger name
to the path, reject extra statements and enforce the same dependency and
tombstone checks. Numbered migrations still cannot install managed triggers.

The release runner applies these rules under the existing release lock.

1. Compare the file and catalog checksums as for ordinary triggers. Include the
   firing condition, timing, deferrability and enabled state in drift checks.
   Leave unchanged definitions alone.
2. When a replacement involves a constraint trigger on either side, verify the
   recorded object, table and ownership before dropping the existing trigger
   with `RESTRICT`. Refuse an unmanaged collision or an internal trigger,
   including a foreign-key trigger. Install the new definition and comment,
   verify the catalog and record the checksum in the same transaction.
3. Keep all complementary triggers in the same transaction, including in a
   batched release. Roll back the failing transaction. After a batch commits,
   resume forward under ADR-0060 decision 4. Never expose half of the pair.

A source change clears the pin under ADR-0060 decision 3. For a pin that still
applies, preserve its definition and firing state across dependency changes.
Refuse the change before dropping a trigger if the runner cannot restore a
retained pin or the pinned conditions would leave a gap or fire twice.
Check the whole set during recovery, removal and any permitted downgrade.

Use distinct names for the new constraints across the schema. PostgreSQL can
apply a named `SET CONSTRAINTS` to several matching constraints. Check for
collisions on other tables too. Install runner support before the first use.
Keep a runner that understands both forms available for rollback. Revert the
trigger definitions together before returning to a runner that only knows the
ordinary form.

### Barcode lookup

Keep the existing permission checks and the host transaction. Use complementary
`WHEN` conditions on the immediate and deferrable paths. Exactly one path must
run for each inserted row. The lookup identifies its intended insert with a
transaction-local setting scoped to that product. An absent, empty or unrelated
value takes the ordinary path. The setting can select timing only. It cannot
authorize a write, supply a validation result or disable enforcement.

The product insert and each conversion are separate operations in one host
transaction. Each operation must pass its own validation before it writes.
A later refusal rolls back the earlier operations too.

1. Load a compatible error mapping. Defer only the two named constraints for
   this lookup. Insert the actual product with its submitted units. Clear the
   setting after the insert. The name, product ID and immediate foreign keys
   retain their existing precedence.
2. With the name claimed, lock the connected units and conversion rows. Use
   the stored product and the validated plugin factor to decide whether the
   ordinary defaults fit or the offered factor must apply first. Check each
   missing pair before writing it. Return the first refusal as a
   `victual_auth.domain_result`. The host rolls back the whole lookup on refusal.
3. On success, set both named constraints to `IMMEDIATE` before inserting the
   barcode. The default trigger checks for any missing pairs before the final
   cache rebuild. Choose trigger names that preserve that firing order. Retain
   the subsequent plugin factor write and its checks. Report success only
   after commit.

A caller that omits the explicit check still faces the triggers at commit.
An unexpected conversion backstop uses the registered fixed message and
request ID. Unmarked product writes retain immediate defaults even under
`SET CONSTRAINTS ALL DEFERRED`. A direct SQL writer can set a matching value
and delay enforcement until commit. The database must still enforce the rule
if that writer changes the setting or updates the row before the check fires.
No privilege change or new database identity follows from this decision.

## Evidence

On 2027-01-01 at `d55b6990`, the tests in [PR 1406](https://github.com/datagen24/victual/pull/1406)
reproduced six missing error details with French PostgreSQL 16.15. Run the
focused stockcoverage filter in that PR with English and French server messages.

On PostgreSQL 15.19 and 16.15, an isolated experiment on the same schema
returned SQLSTATE `0A000` for `CREATE OR REPLACE CONSTRAINT TRIGGER`. To reproduce,
create an initially immediate row constraint trigger, then repeat its definition
with `OR REPLACE`. Dropping and recreating it inside a savepoint and rolling back
restored the original `pg_get_triggerdef` output.

In the same experiment, split both product triggers by matching the lookup name
in complementary conditions. Defer the matching pair and insert a product that
connects global factors of 2^511 and 2^512. With the graph locked, the existing
conversion creation function returned `VQ953` for a factor of 1. A separate
insert with 0.5 reached exactly 2^1022. Ignoring the invalid default until
commit raised `VQ952` and left no product. The experiment selected the factors
directly. It did not exercise automatic selection or concurrent writers.

## Consequences and implementation gates

Replacing a constraint trigger requires a table lock and changes the trigger's
catalog identity. Keep the release lock timeout and test failure between drop
and creation. Before deploying the first pair, rehearse fresh install, upgrade,
restore, interruption, pin recovery, drift repair, tombstones and downgrade on
both supported PostgreSQL majors. Verify old-host behavior with the new schema.

The lookup must preserve the first refusal, conversion and cache sequence use,
and rollback of earlier pairs. Test equal purchase and stock units, a separate
price unit, concurrent name and graph writers, nested inserts, stale settings,
pooled connections, direct writes and failure at commit. Check exact API replies
in both server languages. Retain the existing error path for every caller that
has yet to migrate.
