# ADR-0061: Household assets are individual records, and quantity belongs to the purchase

- **Status:** **Accepted 2026-12-02.** Accepted as merged at `1384f0ef`, with all three
  acceptance prerequisites met; the accepting pull request records the evidence. The
  implementation verification items remain for the implementing pull requests.
- **Decider:** datagen24 (maintainer). Acceptance is its own pull request; see the
  lifecycle rule in [the index](README.md).
- **Evidence:** the spike in [`.devtools/spikes/household-assets/`](../../.devtools/spikes/household-assets/README.md), run on
  PostgreSQL 16.15 on 2026-12-02.
- **Recorded:** 2026-12-01, against `master` at `d9979420`. Design only: it
  changes no code, reserves no migration number and amends no accepted record.
- **Referenced by:** [plan 38](../plans/38-household-inventory.md) question 5,
  [plan 45](../plans/45-lending-and-custody.md) question 8.
- **Builds on:** [ADR-0059](0059-domain-logic-lives-in-postgresql-and-the-application-host-is-a-thin-layer.md)
  (domain operations are PostgreSQL functions) and the Proposed
  [ADR-0064](0064-properties-are-records-above-location-roots.md) (asset placement is a
  property with an optional location).
  This record's functions follow the Proposed
  [ADR-0060](0060-views-functions-and-triggers-have-one-source-file-each-applied-after-the-numbered-migrations.md)
  (one source file per managed object) and
  [ADR-0063](0063-a-transactions-principal-is-established-once-through-gated-database-entry-points.md)
  (the transaction's principal) once those are accepted.

## Context

[Plan 38](../plans/38-household-inventory.md) proposes a household asset: one identifiable
belonging with its own placement, documents and lifecycle. Question 5 asks whether grouped
belongings, such as a set of twelve chairs, carry a quantity, and how fixtures and
replaceable components are represented.

Plan 38 already constrains the answer:

- It rejects modelling belongings as stock, because stock merge and undo rules would then
  govern serial numbers, warranties and disposal history.
- Its verification 6 requires an ambiguous split of a grouped quantity to be refused before
  any partial write.
- Its verification 18 requires repeated entry to create distinct asset identities, and a
  component relationship never to change physical placement silently.

The maintainer answered on 2026-12-01. Assets are tangible, often large, physical objects,
distinct from stock. A set of twelve is bought together, but each item gets its own identity
when it is assigned. Reusable storage boxes kept in a storage unit are assets too. What a
household records is the purchase: for example, twelve new 27-gallon storage tubs under one
SKU, on one receipt.

## Decision

1. **An asset has no quantity.** An object gets its own asset record when it is moved, lent,
   disposed of, valued or inherited on its own. An object only ever handled whole, such as
   a 60-piece socket set in its case, is one asset. A descriptive piece count may be shown;
   it has no behavior. No operation splits or merges assets.
2. **Quantity belongs to an asset purchase.** An asset purchase records one acquisition: its
   date, an optional `shopping_locations` reference for the vendor, its currency and its
   receipt attachments. It has one or more lines. A line records a description, an optional
   SKU or model, an optional product link for descriptive metadata, a quantity and its cost.
   Recording a line with quantity N creates N assets in the same transaction, each
   referencing the line. One named PostgreSQL function performs this, per ADR-0059
   decision 2.
3. **The purchase stays a historical fact.** A line's quantity and cost do not change when
   one of its assets is sold, lost or retired. Each created asset stores its own purchase
   cost. The function assigns costs that sum exactly to the line total, giving any rounding
   remainder to the first assets created. The person may correct an asset's cost later.
4. **Stock purchases stay stock bookings.** An asset purchase holds asset lines only. A
   receipt that also covers groceries attaches to the asset purchase and to the stock
   bookings separately. No asset purchase line changes stock.
5. **A set is a collection kind.** Plan 38's collections group assets for a purpose. A set is
   a collection of kind `set`. It may hold the receipt and a set-level valuation, because a
   matched set can be worth more than its members separately. A set gives its members no
   placement. A kit check-out in plan 45 takes a set or an explicit list of assets.
6. **A storage box is an asset that can contain assets.** Reused tubs and boxes are assets
   with their own identity, purchase and placement. Plan 38's box containment applies to
   them: moving a box changes the effective placement of its contents.
7. **A fixture is a recorded installation.** An asset becomes a fixture through a fixture
   installation into a property, with an optional location, an installation time and a
   removal time. An asset has at most one active fixture installation. While it is active,
   the asset goes with the property, packing and move flows leave it out, and insurance
   (plan 38 stage D) counts it as dwelling, not contents. Some fixtures move, such as a
   window air conditioner, so ending the installation is an ordinary operation and the
   history is kept.
8. **Consumable parts are stock linked to an asset.** Filters, bags and cartridges are stock
   products. An asset records which products it uses. Replacing one is a plan 38 stage B
   service record that books a stock consumption through the existing write path.
9. **Tracked parts are component assets.** A part with its own identity, such as a camera
   lens or a computer's drive, is an asset with a component installation into a parent
   asset, following the shape of battery installations: at most one active installation,
   with history. An installed component takes its parent's placement. Removing it ends the
   installation and requires a placement of its own in the same operation. Cycles are
   refused, and depth is bounded by `hierarchy_depth_limit()`. Batteries keep their existing
   record and installation model.
10. **Existing equipment migrates one row to one asset.** The upgrade creates no purchase
    records, because the current equipment table holds no acquisition data.

## Consequences

- Entering twelve chairs is one purchase line, not twelve forms. The household still gets
  twelve records, which can be labelled, lent, assigned to heirs and disposed of separately.
- No split or merge rule exists for assets, so plan 38 verification 6's refusal of an
  ambiguous split cannot arise. That verification item can be narrowed to containment
  cycles when the plan is next revised.
- A purchase line with a large quantity creates many rows. The function must refuse an
  unreasonable quantity before writing, with a limit chosen at implementation.
- Purchase costs are financial data. Who may read them is plan 38 question 3. Until that is
  answered, the asset purchase has no read rule beyond the one that question sets.
- A fixture installation and a component installation are two more installation records
  beside battery installations. They share one shape, so a later decision may merge them.
- An installed fixture or component cannot be packed or moved directly. Removing it first is
  an explicit step, which matches plan 38's rule that placement never changes silently.

## Options considered

| Option | Why not chosen |
|---|---|
| A quantity on the asset | Assigning, lending or disposing of part of a set needs a split that copies history and re-points documents. That repeats the stock ledger's lot rules, which plan 38 chose to avoid. |
| A set as its own relationship | A collection already groups assets without placement. A separate relationship would duplicate it. |
| Fixtures as property records, not assets | Fixtures need warranties, manuals, maintenance and battery installations, which assets already have. |
| A permanent fixture flag on the asset | Some fixtures move. A flag has no history of when the asset was installed or removed. |
| Consumable parts as component assets | Filters are bought and used up by quantity. Stock already handles that, with undo. |

## Acceptance prerequisites

1. **The maintainer's answers are recorded.** Met 2026-12-01: plan 38 question 5's response
   records them.
2. **The purchase arithmetic works in PostgreSQL.** Met 2026-12-02: the spike's probes P10
   to P12 show twelve assets from one line with costs summing exactly to the total, a
   refused over-limit quantity that writes nothing, and a line unchanged by disposal.
3. **ADR-0064 is accepted first.** Decision 8 of that record defines the placement this one
   uses. Not met until ADR-0064's acceptance merges.

## Implementation verification

These are not acceptance prerequisites. The implementing pull requests must show them,
because they need the production schema and code.

1. A pgTAP test shows that a purchase line of quantity 12 at a total of 100.00 creates
   twelve assets whose costs sum to 100.00. A quantity above the limit writes nothing.
2. A test shows that disposing of one asset from a purchase line leaves the line's quantity
   and total unchanged.
3. A pgTAP test refuses a second active fixture or component installation for one asset, and
   a component cycle.
4. A fixture with an active installation is refused by the pack and move operations. After
   the installation ends, the same operations succeed.
5. An upgrade fixture turns every equipment row into exactly one asset, with its name,
   description and manual, and no purchase.
