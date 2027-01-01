# 45. Lending and custody: a household library and tool crib

Record who holds a household asset, since when, when it is due back, and its condition
when it returns. The same record serves a home library, where books leave the house for
weeks, and a tool crib, where tools go to a person or a project for hours or days.

Status: draft research, 2026-11-27, [issue 1154](https://github.com/datagen24/victual/issues/1154).
This plan accepts no architectural decision and schedules no implementation. The
[plan index](README.md) owns delivery status. No migration number is reserved.

**Depends on:** [plan 38](38-household-inventory.md), household inventory and the
equipment rebuild, stage A. A loan references a [household asset](../glossary.md#household-asset),
and that record does not exist yet.

## Problem and outcome

Plan 38 lists "loaned" as an asset lifecycle state but defines no record behind it. Without
one, the household cannot answer these questions:

- Who has the second copy of a field guide, and has it been out longer than agreed?
- Which tools are not in the workshop right now, and who took them?
- Was the torque wrench returned damaged, and who had it last?
- Which items went to a renovation project, and are they all back?

Success means a person can check an asset out to a holder by scanning its label, see every
open and overdue loan, check the asset back in with its condition, and read the asset's
loan history afterwards.

## Current behavior

Source inspection used `ce24e247c1de1947ab2d34539f73a3fe321b9ed1`. It did not run the
application.

| Existing capability | Evidence | Consequence for this work |
|---|---|---|
| Equipment stores a name, description and manual file name only | `migrations/0041.sql` | No holder, placement or status exists to extend. Plan 38 replaces this record. |
| No lending, borrowing or checkout code exists | Search of `services/`, `controllers/`, `migrations/` and `db/` for loan, lend, borrow and checkout terms | Loans are new tables, services and endpoints. |
| Label kinds are fixed by a `CHECK` | `migrations/0283.pgsql.php` lists `location`, `product`, `stock_entry`, `recipe`, `chore`, `battery` | Scanning an asset needs a new kind through [ADR-0011](../adr/0011-label-namespace.md)'s `vctl:` namespace. Plan 38 stage C already expects to extend label kinds. |
| Plan 38 treats an ISBN as an edition and each copy as its own asset | [Product metadata lookup](38-household-inventory.md#product-metadata-lookup) | A loan always names a copy. Two copies of one edition can be lent to different people. |
| Plan 38 proposes contacts without logins for heirs and service records | [Requirements](38-household-inventory.md#requirements), the intended-inheritance row | Outside borrowers can reuse that contact record. Plan 38 already states that being named grants no access. |
| Book metadata lookup is researched | [Plan 09](09-barcode-lookup-sources.md), the Inventaire entry | ISBN prefill belongs to plans 09 and 38. This plan adds nothing to lookup. |
| Equipment rights are `EQUIPMENT_*` leaves | [Plan 42](landed/42-permission-catalog.md), equipment row | `CHILD` and `GUEST` hold no equipment leaf today. Loan leaves must be added to the catalog. |
| Due dates reach clients through the calendar | `GET /api/calendar/ical`, [Calendar](../manual/using-victual/calendar.md) | Loan due dates can use the same feed. Push notification delivery is still undecided (plan 38 question 6). |

## Scope

Included:

- Check-out and check-in of a single asset, with holder, issuer, dates, condition and notes.
- Kit check-out, where several assets leave together and may return separately.
- Open-loan, overdue and per-asset history views, plus API reads of the same data.
- Scan-to-check-out through an asset label.
- Due dates in the calendar feed.
- Free-form tags with optional values on assets, such as `series: Discworld`, for searching
  the library (question 3).

Excluded:

- Fines, deposits and payments.
- A public catalogue or any page visible without signing in.
- Messages sent to outside borrowers by email, SMS or similar. Sending them would add
  outbound delivery to addresses users configure. AGENTS.md asks that the tree keep no
  user-configured outbound URLs.
- Lending between separate Victual installations, and cribs shared by several households.
- Reservations and holds (question 7, future work).
- A library wishlist (question 3).
- Stock products. A consumable issued with a tool is recorded as an ordinary stock
  consumption booking (see [Consumables issued with tools](#consumables-issued-with-tools)).

## Proposed design

These are design candidates for review, not approved table names or endpoint contracts.

### Loan record

A loan is one asset in the custody of one holder for one period.

| Field | Meaning |
|---|---|
| asset or battery | The household asset or tracked battery lent. Exactly one of the two. Batteries are lendable per the accepted [ADR-0065](../adr/0065-batteries-install-as-packs-into-optional-compartments.md) decision 8. |
| holder | A user or a contact. Exactly one of the two. |
| issued by | The signed-in user who recorded the check-out. |
| lent at | Timestamp of check-out. |
| due on | Optional calendar date. A loan without a due date is never overdue. |
| returned at, received by | Set together at check-in. |
| condition out, condition in | Short free text or a small fixed scale (question 6). |
| kit loan | Optional reference grouping loans checked out together. |
| project | Optional reference to a plan 38 project. |
| notes | Free text. |

Rules:

- An asset or battery has at most one open loan. Two partial unique indexes, one on the
  asset reference and one on the battery reference, where `returned_at IS NULL`, enforce
  this.
- Loan history stays with the item (question 10). A disposed asset keeps its loans, and
  deleting a user or contact that loan history references is refused in normal use.
  Removing old history is an explicit operation in the household's occasional heavy
  database maintenance.
- Returned loans are kept as history. Correcting a wrong entry is an update with its own
  permission, not a delete and re-create.
- The asset's "loaned" state is derived from the existence of an open loan. Storing it as a
  separate column would create two sources for the same fact that could disagree.
- `due on` is a calendar date with no time of day, as [ADR-0042](../adr/0042-refill-dates-are-calendar-dates-derived-from-recorded-fills.md)
  chose for refill dates. Overdue means today's date in the household timezone is after it.

### Custody and placement

Custody and physical placement are separate facts. A lent asset keeps its home placement
from plan 38, which is where it belongs and where it returns to. The loan says who has it now.

Check-in returns the asset to its home placement by default. If it comes back somewhere
else, check-in may record a move through plan 38's placement path in the same transaction.
A loan never writes a placement by itself, and no loan changes stock.

### Holders

A holder is either a user account or a contact, following question 1's answer. A contact is
plan 38's [contact card](38-household-inventory.md#contacts), the same record that heirs and
contractors use. It has no login and gains no access by being a holder. Contacts are
created by hand, including at check-out, from an imported vCard file, or through the native
contact picker in `victual-kit`.

Anyone who may read a loan sees its holder's name, so an overdue list says who has the
item. A contact's other details are personal data and need `CONTACTS_READ`. Creating a
contact is a lending right, so a borrower can be added at check-out; editing, merging and
deleting contacts stay with master-data edit rights. Linking a contact to a
user account is deferred: the maintainer does not expect borrowers to become users often.

### Kits

A kit is a group of assets that leave together, such as six chairs from a set of twelve or
the books for a book club. A socket set handled only as a whole is one asset, so lending it
is an ordinary loan. A kit check-out creates one loan per member asset in a single transaction, linked
by a kit loan reference. Each loan closes independently, so a partial return leaves the
missing members visible as open loans.

A kit check-out takes a set, which is a collection of kind `set`, or an explicit list of
assets, per the accepted [ADR-0061](../adr/0061-assets-are-individual-records-and-quantity-belongs-to-the-purchase.md)
decision 5. Checking out a set may select some of its members.

### Library details

A book copy is an asset whose descriptive fields come from its edition, through plan 38's
metadata entry and plan 09's ISBN lookup. Lending works on the copy. A listing can group
copies by edition and show how many are available.

Books are found through tags and shelves (question 3). A tag is a keyword applied ad hoc,
such as `cookbook` or `signed`, and may carry a value, such as `series: Discworld` and
`series number: 12`. Tag values are text and are searchable; they have no behavior. Tags
extend plan 38's tags, which classify every kind of asset, and are distinct from printed
[labels](../glossary.md#label). Bookcases and shelves are ordinary locations, so a shelf
label and the location tree say where a book belongs.

A wishlist is out of scope. Reading status is not requested. Neither belongs on the loan
record.

### Tool crib details

A tool crib is a defined area for tool storage within one household: a room, a pegboard, or
a rail for outdoor power tools (question 2). It is one or more ordinary locations, and a
tool's home placement is its slot there. No crib record is needed, and the location depth
limit allows a slot under a pegboard under a room under a property.

- A check-in may record damage. Damage should be able to open a plan 38 service record, so
  repair history stays with the tool.
- A tool with an overdue service or calibration record may warn at check-out or refuse it.
  Question 6 decides which. Either way, this needs plan 38 stage B's maintenance records.
- A project reference lets a person close out a project by checking that all its loans are
  returned.

### Consumables issued with tools

Drill bits, blades and abrasives are stock products. Issuing them is a consumption booking
through the existing `StockService` paths, with the usual undo behavior. The booking may
carry the loan or project as a reference for reporting. Plan 38 already states that a link
between an asset and a product never changes stock by itself, and this plan keeps that rule.

### Scanning

Scan-to-check-out needs an asset label kind. Under ADR-0011 that is a `vctl:<uid>` label
over the `labels` mapping table. The kind is added by widening the three `CHECK` constraints
that `0283.pgsql.php` widened for the five existing kinds, and it uses the print and reprint
paths that [plan 32](landed/32-label-kinds.md) established. No new Grocycode type is added.

The check-out flow is: scan the asset, choose the holder, confirm. For a self check-out the
holder is the signed-in user, so `victual-kit` on a phone needs one scan. This release has no
user label kind (question 5).

An NFC tag on an asset may carry the same `vctl:<uid>` payload as its printed QR label, so a
phone can tap instead of scan without a new identity. RFID drawer readers, fixed crib
stations and a credential for children without phones are left to a future research plan.
That plan must keep three constraints from this one:

- A station checks out with the badge holder's own rights, never its own.
- A badge identifies a person and does not authenticate one.
- A reader that infers a removal from a missing tag proposes a loan or reports a
  discrepancy, following [ADR-0012](../adr/0012-observations-are-proposals.md).

Scanner clients retry on poor connections. Check-out and check-in should accept the
optional idempotency key that [ADR-0046](../adr/0046-stock-bookings-accept-an-optional-idempotency-key.md)
defines for stock bookings, so a retried check-out does not fail against the open-loan
constraint or record a second loan.

### Permissions

Loans need leaves in the [ADR-0057](../adr/0057-permissions-are-per-resource-leaves-assigned-through-roles-groups-and-service-packages.md)
catalog. Plan 42 lists the catalog, and adding to it is a change to that plan. The candidates
are below. The parent is whichever domain plan 38 settles for assets.

| Candidate leaf | Allows | Read prerequisite |
|---|---|---|
| `ASSET_LOANS_READ` | Read open loans and history for assets the caller may see | Asset read |
| `ASSET_LOANS_CREATE` | Check out | `ASSET_LOANS_READ` |
| `ASSET_LOANS_CREATE_SELF` | Check out to oneself; child of `ASSET_LOANS_CREATE` | `ASSET_LOANS_READ` |
| `ASSET_LOANS_RETURN` | Check in | `ASSET_LOANS_READ` |
| `ASSET_LOANS_RETURN_SELF` | Check in one's own loans; child of `ASSET_LOANS_RETURN` | `ASSET_LOANS_READ` |
| `ASSET_LOANS_UPDATE` | Correct a recorded loan | `ASSET_LOANS_READ` |
| `CONTACTS_READ` | Read a contact's phone numbers, email addresses, postal address and notes | None |
| `CONTACTS_CREATE` | Create a contact, including at check-out | None |

`CONTACTS_CREATE` is a lending right, granted with `ASSET_LOANS_CREATE`, so an adult can add
a new borrower at the door (question 12). Editing, merging and deleting contacts stay with
master-data edit rights. A holder's name is part of the loan, not of `CONTACTS_READ`
(question 11).

Self check-out, where the caller is both issuer and holder, is the narrower
`ASSET_LOANS_CREATE_SELF`, and returning one's own loans is `ASSET_LOANS_RETURN_SELF`
(question 5). `CHILD` holds only these two, so a child can borrow and return a book but
cannot lend household items to others or create contacts. `ADULT` holds the full rights.

An asset may be marked issue-only. Self check-out of an issue-only asset is refused for
everyone, so a person holding `ASSET_LOANS_CREATE` must issue it. The flag separates seeing
an asset from taking it unsupervised: a child can find where the chainsaw is without being
able to sign it out.

Loan reads must respect plan 38's per-asset visibility. A loan must not reveal a private
asset's name through a shared list, a calendar entry or the API.

### Due dates and reminders

Open loans with a due date appear in the calendar feed for users who may read them
(question 4). This covers reminders for the household without a new delivery channel.

Overdue matters most for an item lent to someone else. The maintainer does not need overdue
reminders for books a household member has out. So a self check-out has no due date unless
the person sets one, a check-out to another person or a contact offers a due date, and the
overdue view lists loans held by others first. MQTT publication of an
overdue count through [plan 18](18-mqtt-state-publication.md) is possible later. Push
notifications wait on plan 38 question 6. Nothing is sent to a contact.

### API and wire contract

New endpoints are additive. Under [ADR-0005](../adr/0005-wire-contract-is-the-invariant.md)
existing response shapes do not change. The OpenAPI document and the response-contract
snapshot are regenerated in the same change, per
[ADR-0024](../adr/0024-the-fork-writes-its-own-clients.md) decision 1. New migrations are
PostgreSQL-only per [ADR-0008](../adr/0008-postgresql-only-runtime-engine.md).

Check-out, kit check-out, check-in and loan correction are named PostgreSQL functions that
the API calls, per [ADR-0059](../adr/0059-domain-logic-lives-in-postgresql-and-the-application-host-is-a-thin-layer.md)
decision 2. Expected refusals, such as an asset already on loan, are returned as structured
results. The open-loan unique index remains the backstop on every write path.

There is no existing lending data to migrate. Existing equipment records gain loans only
after plan 38 has migrated them into assets.

## Dependencies

| Requirement | Why | Status on 2026-11-27 |
|---|---|---|
| Plan 38 stage A: household asset | A loan references an asset | Draft; gated on plan 38 questions 2–5 and 11 |
| Plan 38 contacts | Outside holders | Question 1 answered 2026-12-01; the contact record moves into the same release as loans |
| Plan 38 stage B: service records | Damage on return, calibration checks | Draft |
| Plan 38 collections and sets | Kit membership | Plan 38 question 5 answered 2026-12-01; ADR-0061 accepted 2026-12-02 |
| ADR-0011 label namespace and plan 32's label kinds | Asset labels | Accepted and landed |
| ADR-0057 catalog, plan 42 | Loan leaves | ADR accepted 2026-11-27; catalog not yet implemented |
| ADR-0046 idempotency key | Safe scanner retries | Accepted; defined for stock bookings |

## Alternatives

| Option | Assessment |
|---|---|
| Holder and status columns on the asset | Recommended against. It keeps no history, so it cannot show who had a tool last or report repeated late returns. A kit's partial return also needs one record per member. |
| Model a loan as a stock transfer to a "lent out" location | Recommended against. Assets are not stock. Plan 38 forbids an asset link from changing stock, and a borrower is not a place. |
| Use chores or tasks as the loan record | Recommended against. A task can remind someone to return an item, but it has no holder, asset or condition. The calendar feed covers the reminder. |
| Build loans on the current equipment table before plan 38 | Recommended against. Equipment has no placement or per-copy identity, so loans would need migrating twice. Question 9 records this choice. |
| Separate loan record over plan 38's asset | Recommended. It keeps history, gives the open-loan constraint a single place, and leaves placement and stock alone. |

## Verification and success criteria

1. Checking out an asset that already has an open loan is refused. Repeating the same
   check-out with the same idempotency key returns the first loan and creates no second one.
2. Checking in a loan sets `returned_at` and `received_by`. The asset then shows as available,
   and the loan remains in its history.
3. A kit of four assets checked out together and returned three at a time leaves exactly one
   open loan. The overdue view lists that one asset.
4. A loan due yesterday appears in the overdue view and the calendar feed. A loan due today
   does not appear as overdue. A loan without a due date never does.
5. A user who may see a loan but holds no `CONTACTS_READ` sees the holder's name and none
   of the contact's phone numbers, email addresses, postal address or notes. A user who
   holds `ASSET_LOANS_CREATE` and not `MASTER_DATA_ADD` can create a contact at check-out
   and cannot edit or delete one.
6. A private asset's loan does not appear by name in another user's calendar feed, loan
   list or API response. Compare with a fixture holding a private and a shared asset.
7. Checking in an asset at a location other than its home placement records one move and
   changes no stock. Check the stock journal before and after.
8. Two copies of one ISBN edition can be on loan to different holders at the same time.
9. Scanning a printed asset label opens the check-out flow for that asset. A retired label
   is refused through the existing retirement behavior.
10. The suite's coverage figure is no lower after the change, per the floor in AGENTS.md.
11. A `CHILD` account checks a book out to itself and returns it. The same account is
    refused when it names another holder, when it creates a contact, and when the asset is
    issue-only. An `ADULT` can issue the issue-only asset to the child.
12. Searching for `series: Discworld` returns every book tagged with that value and no book
    tagged only `series`. A self check-out has no due date unless one is set, and the
    overdue view lists loans held by others before loans held by household members.
13. Deleting a contact that a returned loan references is refused. The loan, its holder's
    name and the disposed asset it belongs to remain readable.

## Open questions

1. Who can be a holder: household users only, or contacts without a login as well?
   Maintainer decision. Users only removes the contact dependency and `CONTACTS_READ`.

   > **Response:** The maintainer answered on 2026-12-01. Contact cards, a card file, work
   > well for loans, and people the household lends to are not expected to need accounts.
   > Contacts should be importable through CardDAV or the phone app's contacts. Recorded in
   > plan 38's [Contacts](38-household-inventory.md#contacts) section; CardDAV
   > synchronization is plan 38 question 13 because of the outbound-URL rule.
2. Is the tool crib for one household, or shared across several, such as a street or a
   makerspace? Recommendation: one installation. Sharing across installations is excluded
   above; a shared crib inside one installation depends on plan 38 question 2.

   > **Response:** The maintainer answered on 2026-12-02. A tool crib is typically a defined
   > area for tool storage: a room, a pegboard, or a rail for outdoor power tools. It is part
   > of one household; the crib is modelled as locations.
3. Does the library need reading status, series or a wishlist? Maintainer decision. These
   would attach to the asset or edition, not to loans.

   > **Response:** The maintainer answered on 2026-12-02. A semi-ad-hoc labelling system of
   > keywords to search by, and a shelf location system. Key and value pairs could carry a
   > series. A wishlist is nice to have but not directly in scope. The plan calls these
   > keywords tags, because a label in Victual is a printed identity.
4. Who receives due and overdue reminders, and on which channel: the calendar feed only, or
   also MQTT or a push client? Maintainer decision; push depends on plan 38 question 6.

   > **Response:** The maintainer answered on 2026-12-02. The calendar. Overdue for books is
   > not a high priority, but it is when an item is lent to someone.
5. May a user check an asset out to themselves, and does `CHILD` hold that right? Does
   scanning a person need a user label kind? Maintainer decision; shapes the leaves.

   > **Response:** The maintainer answered on 2026-12-01. Self check-out and self return are
   > their own narrower rights under the full ones. `CHILD` holds only those two. An asset
   > may carry an issue-only flag that refuses self check-out. A user label kind is still
   > under discussion: the maintainer is researching RFID labels for tool crib drawers, with
   > readers, and user control built into them.
   >
   > The maintainer settled the last part on 2026-12-02. This release has no user label kind;
   > the phone is the credential. A child will need an option other than a phone later. RFID
   > tags, drawer readers and crib stations are a future research plan, not part of this one.
   > The maintainer already uses NFC for 3D printer spools and has equipment for it, but NFC
   > is not ideal inside a drawer, so the drawer approach is still open.
6. Should an overdue service or calibration warn at check-out or refuse it? Is condition free
   text or a fixed scale? Maintainer decision; needs plan 38 stage B.

   > **Response:** To be decided; the maintainer left it open on 2026-12-02.
7. Are reservations or holds needed, where someone queues for an asset that is out?
   Maintainer decision. Excluded until answered.

   > **Response:** Future work, the maintainer answered on 2026-12-02.
8. How is a kit defined: an explicit list at check-out, a plan 38 box, or a collection?
   Depends on plan 38 question 5.

   > **Response:** Answered through plan 38 question 5 on 2026-12-01. A kit is a set, which
   > is a collection kind, or an explicit list of assets. Recorded in the Proposed
   > [ADR-0061](../adr/0061-assets-are-individual-records-and-quantity-belongs-to-the-purchase.md).
9. Should a minimal version ship against the current equipment table before plan 38?
   Recommendation: no, because loans would migrate twice. Maintainer decision.

   > **Response:** No, the maintainer agreed on 2026-12-02.
10. What happens to loan history when a contact or user is deleted, or an asset is disposed
    of? Depends on plan 38 question 8's retention rules.

    > **Response:** The maintainer answered on 2026-12-02. Loan history stays with the item.
    > Old assets are not expected to be purged often; purging is part of a twice-yearly or
    > as-needed heavy database maintenance. So deleting a contact or user that loan history
    > references is refused in normal use, a disposed asset keeps its loans, and removing
    > that history is an explicit maintenance operation.
11. Does anyone who can read a loan see the holder's name, with only phone, email, address
    and notes behind `CONTACTS_READ`? Recommendation: yes, so an overdue list names who has
    the item. Maintainer decision.

    > **Response:** Yes, answered by the maintainer on 2026-12-01.
12. Is creating a contact a lending right, so an adult can add a borrower at check-out, while
    editing, merging and deleting contacts stay with master-data edit rights?
    Recommendation: yes. `ADULT` does not hold `MASTER_DATA_ADD` under plan 42, so placing
    contact creation there would stop an adult from lending to someone new. Maintainer
    decision.

    > **Response:** Yes, answered by the maintainer on 2026-12-01.
