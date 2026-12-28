-- Before the cut-over at 0322: 0303.
--
-- Legacy retirements: kept as history, closed at creation, never revivable. The snapshot's row
-- id can equal a booking's stock_row_id, but nothing proves the booking belongs to the same
-- database generation, so no booking, epoch or deadline is inferred. A function, so pgTAP can
-- show that a second run writes nothing.
CREATE OR REPLACE FUNCTION backfill_legacy_stock_label_retirements() RETURNS BIGINT LANGUAGE sql AS $$
	WITH inserted AS (
		INSERT INTO stock_label_retirements (label_uid, retired_at, snapshot, cause, outcome, reason, closed_at)
		SELECT l.uid, l.retired_at, l.retirement_snapshot, 'legacy', 'declined', 'legacy', l.retired_at
		FROM labels l
		WHERE l.kind = 'stock_entry' AND l.retired_at IS NOT NULL
			AND NOT EXISTS (SELECT 1 FROM stock_label_retirements e WHERE e.label_uid = l.uid)
		RETURNING 1)
	SELECT count(*) FROM inserted
$$;
