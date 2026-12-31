# Label printing

One path. Every kind Victual can label — locations, products, stock entries, recipes,
chores and batteries — prints through the same subsystem; there is no separate webhook path
left to configure.

## The label subsystem (plans 25, 27 and 32)

Set `FEATURE_FLAG_LABELS` to `true` and `FILE_STORAGE` to `database`
([Configuration](../configuration.md#feature-flags) — the second is required by the first
and checked at startup). A label is an opaque identity (`vctl:<uid>`, resolved by a mapping
table Victual owns rather than an encoded row id). A print request enqueues a job, a
delivery worker claims and renders it, and a reprint replays the retained artifact rather
than re-running whatever booking produced it.

**In the browser:**

- **`/labeltemplates`** lists templates with `LABEL_TEMPLATES_READ` and
  `LABEL_TEMPLATE_VERSIONS_READ`. The designer at `/labeltemplate/{id}` also requires
  `LABEL_PRINTERS_READ`, `LABEL_MEDIA_PROFILES_READ`, `LABEL_DRIVERS_READ` and
  `LABEL_ASSETS_READ`. Creating a template requires `LABEL_TEMPLATES_CREATE`. Editing,
  previewing and publishing require `LABEL_TEMPLATES_UPDATE`. Uploading assets and
  adding starter fonts require `LABEL_ASSETS_CREATE`.
  A template is validated against its own document model on every save; the designer
  cannot produce anything the validator would reject. Creating a template asks for the
  entity kind it is for — one of the six above. A text element needs a stored font, because
  a template pins the font it prints with. **Add starter fonts**, under "Fonts and images",
  stores the bundled Noto Sans, Noto Sans Bold and Noto Sans Mono (SIL Open Font License
  1.1). You can also upload your own TTF or OTF. Label width is always across the roll and
  label length along the tape. **Reading orientation** sets which edge is the top of the
  design: turned 90°, the tape length runs across the canvas, so a long label can be read
  sideways. Each element except a line can also be rotated in 90° steps from its properties.
  The rendered preview shows the label as it leaves the printer. A field prints the value
  as Victual stores it, with one exception: a stock entry's best before date prints nothing
  when the product never expires. Victual stores that case as the date 2999-12-31, and the
  stored date does not change.

  An element must fit on the canvas: across the roll always, and along the tape when the
  label has a fixed length. Saving refuses an element that runs past either edge and names
  it. The dashed outline on the canvas is the margin. An element that crosses it is saved,
  and the designer names it under the canvas, because it may be cut off or print too close
  to the edge.

  **Printable width.** Set the label width to what the printer can print, not to the tape's
  width. On a QL-820NWB, 62 mm DK-22251 black and red tape (`62red`) prints **58.42 mm**:
  the tape keeps a fixed 1.78 mm margin on each side. That is 690 dots at 300 dpi. Plain
  62 mm DK-22205 tape (`62`) prints 58.9 mm, 696 dots, which is Brother's figure. A new
  template starts 58.42 mm wide.

  The renderer draws on the printer's width, whatever the canvas says. So a preview or a
  print is refused (`element_outside_media`) when an element reaches past the printable
  width, and the refusal names the element. A canvas wider than the printable width still
  prints when every element stays inside it: a 58.9 mm canvas with 2 mm margins puts its
  content within 56.9 mm.

  A print uses the template's *default version*, not its draft and not its newest version.
  **Version that prints** in the designer shows which version that is, warns when a newer
  version exists, and **Print with this version** changes it. **Publish a version** makes the
  new version the default while **Print with the version I publish** is ticked, which it is
  by default. Through the API, `POST /api/labels/templates/{id}/publish` moves the default
  only when its body sends `"make_default": true`; the first version is always the default.
  `PUT /api/labels/templates/{id}/default-version` sets it directly.

  The canvas draws each field as its key, and **Render a preview** fills the draft with
  example values. Neither shows a real value that is too long for its box. **Preview a real
  record** does: enter the number at the end of a record's edit page address, for example
  `12` for `/stockentry/12`.

  - The designer renders the version chosen under **Version that prints** with that
    record's real values, through the same renderer and media profile as a print.
  - A refusal names the element that does not fit.
  - The draft is not used, so publish an edit before previewing it this way.
  - A record that has no label yet is rendered with example values, and the designer says so.

  A text element's box bounds its text down as well as across. Each line takes the type size
  times the line spacing, so 9 pt at 1.2 needs a box at least 3.9 mm tall for one line.
  **When it does not fit** decides what happens to a value too long for the box:

  - *Refuse the label* prints nothing and names the element.
  - *Shorten with an ellipsis* keeps the lines that fit and ends the last one with "…".
  - *Shrink, to a floor* makes the type smaller, down to the smallest size, then refuses.

  A refused preview or print names the element in the designer and on the job.
- **`/labelprinters`** requires `LABEL_WORKERS_READ`, `LABEL_PRINTERS_READ` and
  `LABEL_DRIVERS_READ`. Register a worker with `LABEL_WORKERS_CREATE`. Editing a
  worker, issuing credentials, pairing and revoking access require `LABEL_WORKERS_UPDATE`.
  Creating or changing a printer requires `LABEL_PRINTERS_CREATE` or `LABEL_PRINTERS_UPDATE`
  respectively, plus the media profile, driver and asset reads above. Deleting a printer
  requires `LABEL_PRINTERS_DELETE`.
- **`/labelprintjobs`** shows the queue and the printer each job targets. It requires
  `PRINT_JOBS_READ`, `PRINT_ATTEMPTS_READ`, `LABEL_PRINTERS_READ`,
  `LABEL_PRINTER_STATUS_READ` and `LABEL_RENDER_REQUESTS_READ`. States include
  `awaiting_artifact`, `queued`, `claimed`, `sent`, `reported`, `failed`, `blocked`,
  `uncertain`, `uncertain_but_reported`, `awaiting_authorization`, `cancelled` and
  `dead_lettered`. A `printed` outcome appears as `reported` in this view.
- A print action on each kind's own page: the product form, the stock entries list and
  form, the recipe form and list, the chore form and overview, and the battery form and
  overview. Each offers a printer picker and a button that requests a label for that one
  record.
- **Labels for everything under a location**, on that location's edit page. **Preview**
  lists what would print and what is skipped, and **Print** queues exactly that list. A
  location that already has a valid label is skipped unless you tick the reprint option.
  Inactive locations are always skipped. The location itself is included only when you
  tick that option, and one batch covers at most 200 locations.

**Five operations** are available under `/api/labels`:

| Operation | POST path |
|---|---|
| Print a new label | `/api/labels/{kind}/{id}/print` |
| Print revised data with the same identity | `/api/labels/{kind}/{id}/revised-print` |
| Reprint retained bytes | `/api/labels/jobs/{jobId}/reprint` |
| Cancel a job | `/api/labels/jobs/{jobId}/cancel` |
| Promote a preview to a print job | `/api/labels/artifacts/{artifactId}/promote` |

`kind` is `location`, `product`, `stock_entry`, `recipe`, `chore` or `battery`.
The entity pages expose printing without typing these paths. Locations also retain
`/api/labels/locations/{locationId}/print` and `/revised-print` under the same prefix, and
add `/print-subtree` for the batch above. Its body takes `include_root`,
`reprint_existing` and `dry_run`, each `false` unless sent.

New and revised prints require `LABELS_PRINT` and access to the record. A location,
product, recipe, chore or battery requires `LOCATIONS_READ`, `PRODUCTS_READ`,
`RECIPES_READ`, `CHORES_READ` or `BATTERIES_READ` respectively. A stock entry needs
both `STOCK_ENTRIES_READ` and `PRODUCTS_READ`. Victual also checks the fields the
template uses. A stock entry label with the unit name needs `QUANTITY_UNITS_READ`,
for example.

Reprinting retained bytes requires `LABEL_JOBS_REPRINT`, cancelling a job requires
`LABEL_JOBS_CANCEL` and promoting a preview requires `LABEL_ARTIFACTS_PROMOTE`.
These operations capture no fresh data. A print request returns `202` when the job
exists. A worker still has to produce bytes that Victual verifies.

**Purchasing.** The purchase and inventory-correction forms carry their own "label per
booking" / "label per unit" choice (the `stock_label_type` field). When a booking adds
stock with either option set, the booking issues the label and enqueues its print job
itself, in the same transaction as the stock entry and its booking — a purchase that
cannot label succeeds at neither. No printer picker exists on those forms: the job goes
to the default printer (the first active one) and the `stock_entry` kind's default
template.

A product whose `auto_reprint_stock_label` setting is on and whose due date changes
because it was opened, frozen or thawed gets its label reprinted (a revised print, same
identity) only if one was already printed for that entry. Opening or moving stock never
mints a first label on its own.

**Undoing a consumption.** Consuming a stock entry's whole amount retires its label: a scan
of the sticker answers `retired` and shows what the entry held. When that consumption is
undone within 30 days, the undo restores the same stock entry and the same label works again. Its sticker scans as the restored stock entry, and nothing needs to be
printed ([ADR-0037](../../adr/0037-an-undo-of-a-whole-row-consumption-revives-the-stock-entry-label-it-retired.md)).

The undo's notice says what happened to the labels:

| Notice | Meaning |
|---|---|
| The ordinary success message only | The undo touched no label that a consumption retired. |
| "N stock entry label(s) restored" (success) | Each of those stickers works again. |
| "N stock entry label(s) stay retired; print new labels" (warning) | Those stickers stay retired. Print a new label for the restored entry. |

An undo of several entries at once, such as a recipe or a multi-entry consumption, can show
both lines. A label stays retired in these cases:

- The undo comes 30 days or more after the consumption.
- Another entry has taken the consumed entry's internal id, so the stock comes back as a new
  entry.
- The booking no longer matches the label, for example after a product merge or a stock unit
  change.

Some labels are never restored and are not mentioned in the notice: labels retired before
this version, and labels retired by deleting a product or undoing a purchase. A scan of them
still answers `retired`. A refused undo changes no label and shows no label message.

Undoing a stock booking requires `STOCK_BOOKINGS_UNDO`. Scanning a restored stock
entry label needs `STOCK_ENTRIES_READ` and `PRODUCTS_READ`. Restoring a label does
not restart old jobs, even after an authorized retry. Request a new print or reprint. API clients
read the same counts from the `Victual-Label-Revival` response header of the three undo
operations ([REST API](rest-api.md)).

**Registering a printer and a worker.** On `/labelprinters`, follow these steps.

1. Save a worker in declared or paired mode in the worker form.
2. Select the worker. **Issue credential or pairing material** issues the worker key
   (declared mode) or pairing material (paired mode). **Issue renderer credential** issues
   the renderer key for the same worker. The page shows each value once, prefixed with the
   field name a deployment stores it under: `worker-key` or `renderer-key`, the two keys of
   the Helm chart's label credentials Secret. Store the value before you leave the page.
3. Deploy the worker and the renderer with those keys. When the worker starts, it
   registers its driver, and the worker form shows the time of its last registration.
4. Register the printer for that worker in the printer form, choosing the driver version
   the worker published.

**Revoke worker credentials** invalidates every worker key and renderer key issued for the
selected worker and ends its pairing sessions. Issue both keys again afterwards. The same
operations are available through the administrative API: `label-admin-printer-*`,
`label-admin-worker-*`, `label-admin-issue`, `label-admin-pairing`,
`label-renderer-credential` and `label-admin-revoke` in `routes.php`.

**Upgrading the worker to a new driver version.** A worker registers its driver at every
start, and a registered driver version cannot change. A worker whose geometry changed
publishes a new version and advertises only that one. Until an administrator moves each
printer to it, Victual refuses new prints for that printer (`missing_capability`), and a job
that was already queued records a `blocked` attempt with zero bytes sent. On `/labelprinters`,
open the printer, choose the new driver version and select **Move to selected driver
version** (`POST /api/labels/printers/{printerId}/schema-version`). The move derives a new
media profile from the new version.

`brother.ql` 1.2 is such a version: it corrects `62red` from 696 to 690 dots. After the
move, a reprint of a label rendered before it is refused with `media_incompatible`, because
the retained bytes are 696 px wide and the printer's profile is 690. A reprint never
resizes stored bytes. Request a revised print instead: it keeps the label's identity and
renders it again at the new width.

A worker rotates its own credential through `POST /api/labels/credentials/rotate`
(`labels-rotate`), authenticating with that credential. Worker credentials are independent
of household user accounts and authorize the worker protocol for claiming jobs, submitting
results and reporting printer status. Deploy and pair the worker/renderer software
separately from Victual; see [Deployment](../../../deploy/README.md) for these workloads.
