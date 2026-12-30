-- @alters outbox, victual_auth.event_types
-- Wait for writers and active FOR UPDATE claims before taking the backfill snapshot.
-- A claimant must be able to update delivery state before it releases its row lock.
-- Plain reads may continue until the backfill and its managed trigger commit.
LOCK TABLE outbox IN EXCLUSIVE MODE;

INSERT INTO victual_auth.event_types (event_type, area, versions) VALUES
    ('stock.transaction_booked', 'stock', '{1}'),
    ('label.print_requested', 'labels', '{1}');

UPDATE outbox SET event_version = 1
WHERE event_version IS NULL AND event_type IN ('stock.transaction_booked', 'label.print_requested');
