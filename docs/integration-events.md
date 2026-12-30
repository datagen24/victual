# Integration event contracts

Under [ADR-0059 decision 3e](adr/0059-domain-logic-lives-in-postgresql-and-the-application-host-is-a-thin-layer.md), the outbox identifies each event by its integer `id`. Consumers select a contract by
`event_type` and `event_version`. The two contracts below accept version 1 and rows
whose version is NULL. The PHP producers write event version 1. Both contracts keep the integer
`payload_version` at 2 inside the JSON object.

## Stock bookings

The InfluxDB drain reads `stock.transaction_booked`. Its payload describes the booking
at the end of the database transaction. A retry uses the stored facts and timestamps.

| Field | Type and meaning |
| --- | --- |
| `event_id` | UUID string identifying this occurrence. Every InfluxDB point includes it. |
| `transaction_id` | String identifying the ledger transaction. An undo can reuse it and produce a separate event. |
| `occurred_at` | Timestamp string for the stock snapshot. The producer writes UTC with six fractional digits and a trailing `Z`. |
| `bookings` | Array of ledger rows ordered by booking ID. Each object has integer `booking_id` and `product_id`, numeric `amount`, numeric or null `price`, string `transaction_type`, integer `undone` (0 or 1), and timestamp string `row_created_timestamp`. |
| `stock` | Array of stock snapshots for the affected products. Each object has integer `product_id`, numeric `amount` and numeric `value`. A product that left stock has zero amount and value. |

An active purchase with a known price produces a `price_paid` point at the booking
timestamp. A missing price or a legacy zero marked unknown produces no price point.
Each stock snapshot produces a `stock_value` point at `occurred_at`. A payload from
the older transaction-ID-only format still fails validation and goes to the dead letter
queue.

## Label print requests

The print pipeline reads `label.print_requested`. The job and each attempt refer to
the same event through `outbox_id`. An exact reprint creates a new job and event over
the retained artifact.

| Field | Type and meaning |
| --- | --- |
| `label_uid`, `kind` | The opaque label identifier and its entity kind, both strings. Supported kinds are `location`, `product`, `stock_entry`, `recipe`, `chore` and `battery`. |
| `operation`, `printer_id` | The operation string (`issue`, `reprint`, `revised_print` or `promote_preview`) and the integer ID of the assigned printer. |
| `captured_fields` | Object mapping the field names selected for the label to their captured string values. |
| `capture` | Object with integer `id` and strings `digest`, `locale` and `timezone` for the captured data and its formatting. |
| `template` | Object with integer `template_id` and `template_version_id` and string `document_digest`. All three are null when the job has no template version. |
| `profile` | Object with integer `id` and `version` and string `digest` identifying the media profile. |
| `artifact` | Object with integer `id`, `byte_length`, `width_px`, `height_px`, `dpi_x` and `dpi_y`, and strings `form`, `byte_digest` and `color_mode`. These identify the stored bytes, their format and their dimensions. |

A job waiting for its render carries a placeholder artifact with ID 0. The renderer
result attaches the verified artifact and updates that reference in the same outbox row.
A job becomes eligible for a print attempt once it has an attached artifact. The worker
fetches the bytes using its claim.

## Rolling upgrades

Consumers check the event version before decoding its payload. An unsupported version
sets `dead_lettered_at` and records the reason in `last_error`. For a print request,
the application also sets the job outcome to `dead_lettered` before issuing a new attempt.

Migration 0332 registers `stock.transaction_booked` for `stock` and `label.print_requested`
for `labels` in `victual_auth.event_types`. It fills NULL versions on existing rows of
these two types, including delivered and dead-lettered events. The migration waits for transactions that
write or lock outbox rows. New writes and claims wait until the backfill commits.
Plain reads can continue. By then, an insert trigger assigns version 1 to these two types
when an older host omits the version.
The job, attempt and payload retain their original identifiers.

Older hosts ignore `event_version`. Keep producers on the existing payload and version
while those hosts can process render results, issue print claims or drain stock events.
A worker that already received a claim can finish its attempt. Introducing another
version requires deploying consumers that understand it before a producer writes it.
