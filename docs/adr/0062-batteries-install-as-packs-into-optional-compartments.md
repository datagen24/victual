# ADR-0062: A battery is a pack or matched set, installed into optional compartments with explicit transfer

- **Status:** **Proposed.** Nothing here constrains work until the maintainer accepts it in a
  separate pull request.
- **Decider:** datagen24 (maintainer). Acceptance is its own pull request; see the
  lifecycle rule in [the index](README.md).
- **Recorded:** 2026-12-01, against `master` at `d9979420`. Design only: it changes no code,
  reserves no migration number and amends no accepted record.
- **Referenced by:** [plan 38](../plans/38-household-inventory.md) question 4,
  [plan 45](../plans/45-lending-and-custody.md).
- **Builds on:** [ADR-0059](0059-domain-logic-lives-in-postgresql-and-the-application-host-is-a-thin-layer.md)
  (domain operations are PostgreSQL functions), and the Proposed
  [ADR-0060](0060-properties-are-records-above-location-roots.md) (placement) and
  [ADR-0061](0061-assets-are-individual-records-and-quantity-belongs-to-the-purchase.md)
  (no quantity on an identity record).

## Context

`batteries` (migration 0013, later extended) holds a name, description, free-text `used_in`
and `charge_interval_days`. `battery_charge_cycles` is an undoable charge journal. Batteries
have labels under [plan 32](../plans/landed/32-label-kinds.md). Nothing records which device
holds a battery, where a spare is, or what a device accepts.

[Plan 38](../plans/38-household-inventory.md) already requires that:

- a tracked battery has at most one active installation, and concurrent writes cannot
  install it in two assets;
- an asset's required battery size, chemistry and count are recorded separately from the
  batteries installed in it;
- disposable cells are stock, replaced through maintenance, and never enter the charge
  journal;
- existing `used_in` text is kept, and no relationship is inferred from it.

Question 4 asks what one battery record identifies, whether a transfer needs confirmation,
and whether compartment occupancy is enforced. The maintainer answered on 2026-12-01 and
added a constraint: a hot-swappable tool pack may move between tools and a charger several
times a day, and for those batteries the charge count is important.

## Decision

1. **A battery record is one pack or one matched set.** It identifies what the household
   charges and installs as one unit. A `cell_count` describes a set, such as four AA cells,
   and has no behavior beyond decision 5's count. A set cannot be partly installed. Cells
   that go to different devices are separate records.
2. **A battery installation is its own record.** It holds the battery, the asset, an optional
   compartment, an installation time and a removal time. A partial unique index on the
   battery where the removal time is NULL backstops the one-active-installation rule on every
   write path. Installing, removing and transferring are named PostgreSQL functions.
3. **A transfer is explicit.** Installing a battery that has an active installation elsewhere
   is refused unless the request states that it is a transfer. The refusal is a structured
   result naming the current asset, so a client can ask "Move pack 3 from drill to circular
   saw?" and resubmit. A confirmed transfer closes the old installation and opens the new one
   in one transaction. The confirmation is one tap or one scan, because tool packs move often.
4. **Compartments are optional.** An asset may declare compartments, each with a form factor,
   a cell count and an optional chemistry. An asset with none accepts installations without
   compartment checks.
5. **A declared compartment enforces count and form factor.** An installation is refused if
   the installed batteries' `cell_count` would exceed the compartment's count, or if the
   battery's form factor differs from the compartment's. Only tracked batteries count.
6. **Chemistry is a warning.** A chemistry mismatch, such as NiMH in an alkaline compartment,
   is allowed and returned with a warning.
7. **An uninstalled battery has a placement.** It uses the asset placement shape from
   ADR-0060 decision 8: a property with an optional location. Removing a battery records its
   placement in the same operation; the caller may leave it unplaced.
8. **Batteries are lendable.** A [plan 45](../plans/45-lending-and-custody.md) loan references
   either an asset or a battery. A battery on loan may still be installed in an asset the
   holder borrowed with it.
9. **The charge journal is unchanged.** Charge cycles keep their current table, undo and
   endpoints. Existing batteries migrate without installations or placement, and `used_in`
   stays as text.
10. **A charger is a charging compartment, and seating a battery in it records a charge.** An
    asset may declare a compartment as charging, with a bay count and form factor like any
    other compartment. Installing a battery in a charging compartment records a charge cycle
    in the same transaction. The cycle is an ordinary journal entry and is undone through the
    existing journal. Removing the battery from the charger does not undo the cycle. Moving a
    battery from an asset into a charging compartment needs no transfer confirmation, because
    it is the routine move for a hot-swapped pack.
11. **A battery may record a rated cycle count.** An optional `rated_cycles` value is shown
    against the journal's cycle count, as a measure of wear. It is a display only: reaching
    it refuses nothing and books nothing.

## Consequences

- A pack swapped between tools has a history of where it was, and its charge count stays in
  the journal it already has.
- Compartment checks catch stale data. A forgotten removal shows as a refused installation,
  which prompts someone to close it.
- A household that never declares compartments sees none of the checks.
- Decision 3 adds a confirmation to every move between devices except a move onto a charger.
  The move from a charger back into a tool still needs confirmation; open question 1 asks
  whether it should.
- Decision 10 counts every seating in a charger as one cycle, including a short top-up. The
  count approximates wear; it is not a measured full-cycle equivalent.
- Batteries and assets share placement and loans but stay separate records. A later decision
  may make a battery a kind of asset.

## Options considered

| Option | Why not chosen |
|---|---|
| One record per cell always | A set of four AA cells charged and used together would need four installations and four journals. |
| A quantity on a battery record | Partial installation of a set would need split rules, which ADR-0061 rejected for assets. |
| Close the old installation silently on transfer | A mistaken scan would take a battery out of a smoke detector's record without notice. |
| Require removal before every installation | Two steps for each swap of a tool pack. |
| Enforce chemistry | Substituting NiMH for alkaline cells is legitimate. |
| Make every battery an asset now | Batteries already have labels, a journal and endpoints. Merging them changes the wire contract for no requested behavior. |

## Open questions

1. **Does moving a battery out of a charger need confirmation?** Decision 10 removes the
   confirmation for a move onto a charger. A hot-swapped pack returns from the charger to a
   tool as often as it goes the other way. Recommendation: no confirmation for a move out of a
   charging compartment either, because a charger is not where a battery is meant to stay.
   Maintainer decision.

## Answered questions

The maintainer answered both of this record's original open questions on 2026-12-01:
whether a charger is a compartment that records a charge ("charger yes", now decision 10),
and whether a battery records a rated cycle count ("rated cycle count yes", now decision 11).

## Acceptance prerequisites

1. A pgTAP test shows two concurrent installations of one battery, with one refused.
2. A test shows an installation without the transfer flag refused with the current asset in
   the structured result, and the same request with the flag succeeding and closing the old
   installation.
3. A pgTAP test refuses an installation that would exceed a compartment's count, refuses a
   form-factor mismatch, and accepts a chemistry mismatch with a warning.
4. A pgTAP test shows that seating a battery in a charging compartment records one charge
   cycle, needs no transfer flag when the battery comes from a tool, and that undoing the
   cycle through the journal leaves the installation in place.
5. An upgrade fixture shows every existing battery, its charge cycles, its label and its
   `used_in` text unchanged, with no installation created.
