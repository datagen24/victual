-- @depends: stock_current
-- A row with a booking_id describes a ledger entry. The remaining rows give each
-- touched product's stock after the booking, including products that left stock.
CREATE OR REPLACE FUNCTION stock_booking_event_facts(p_transaction_id TEXT)
RETURNS TABLE (booking_id INTEGER, product_id INTEGER, amount DOUBLE PRECISION, price DOUBLE PRECISION,
	transaction_type TEXT, undone SMALLINT, row_created_timestamp TIMESTAMPTZ, value DOUBLE PRECISION)
LANGUAGE sql STABLE SECURITY INVOKER AS $$
	WITH ledger AS MATERIALIZED (
		SELECT l.id, l.product_id, l.amount, l.price, l.legacy_zero_price, l.transaction_type, l.undone, l.row_created_timestamp
		FROM public.stock_log l
		WHERE l.transaction_id = p_transaction_id
	),
	touched AS (
		SELECT l.product_id, min(l.id) AS first_booking FROM ledger l GROUP BY l.product_id
	),
	facts AS (
		SELECT l.id AS booking_id, l.product_id, l.amount,
			CASE WHEN l.legacy_zero_price = 0 THEN l.price END AS price,
			l.transaction_type, l.undone, l.row_created_timestamp, NULL::double precision AS value,
			0 AS section, l.id AS position
		FROM ledger l
		UNION ALL
		SELECT NULL, t.product_id, COALESCE(s.amount, 0), NULL, NULL, NULL, NULL, COALESCE(s.value, 0),
			CASE WHEN s.product_id IS NULL THEN 2 ELSE 1 END, t.first_booking
		FROM touched t
		LEFT JOIN LATERAL (
			-- The view supplies own-stock values even when only a child is on hand.
			SELECT c.product_id, c.amount, c.value FROM public.stock_current c
			WHERE c.product_id = t.product_id LIMIT 1
		) s ON true
	)
	SELECT f.booking_id, f.product_id, f.amount, f.price, f.transaction_type, f.undone, f.row_created_timestamp, f.value
	FROM facts f ORDER BY f.section, f.position;
$$;
