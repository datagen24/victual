-- Before the cut-over at 0322: 0304.
--
-- Invariants I1 to I3 of ADR-0036 section 3, for one product or all. Empty when they hold.
--   I1: a row with amount > 0 holds contributions summing to its amount.
--   I2: a booking with allocations has allocations summing to its amount.
--   I3: a lot with a `recorded` or `derived` allocation has live allocations (counted as
--       stock_log_lineage_delta() counts bookings) summing to its contributions.
CREATE OR REPLACE FUNCTION stock_lineage_violations(p_product INTEGER DEFAULT NULL)
RETURNS TABLE (invariant TEXT, subject_id INTEGER, expected DOUBLE PRECISION, actual DOUBLE PRECISION)
LANGUAGE sql STABLE AS $$
	SELECT 'I1', s.id, s.amount, COALESCE(sum(rl.amount), 0)
	FROM stock s LEFT JOIN stock_row_lots rl ON rl.stock_row_id = s.id
	WHERE (p_product IS NULL OR s.product_id = p_product)
	GROUP BY s.id, s.amount
	HAVING (s.amount > 0 OR count(rl.id) > 0) AND NOT COALESCE(stock_amounts_equal(s.amount, COALESCE(sum(rl.amount), 0)), false)
	UNION ALL
	SELECT 'I2', l.id, l.amount, sum(bl.amount)
	FROM stock_log l JOIN stock_booking_lots bl ON bl.booking_id = l.id
	WHERE p_product IS NULL OR l.product_id = p_product
	GROUP BY l.id, l.amount
	HAVING NOT COALESCE(stock_amounts_equal(l.amount, sum(bl.amount)), false)
	UNION ALL
	SELECT 'I3', n.lot_id, n.net, COALESCE(h.held, 0)
	FROM (
		SELECT bl.lot_id, sum(stock_log_lineage_delta(l.transaction_type, bl.amount)) AS net
		FROM stock_booking_lots bl JOIN stock_log l ON l.id = bl.booking_id
		JOIN stock_log lot ON lot.id = bl.lot_id
		WHERE l.undone = 0 AND bl.basis <> 'unknown' AND (p_product IS NULL OR lot.product_id = p_product)
			AND NOT EXISTS (SELECT 1 FROM stock_booking_lots u WHERE u.lot_id = bl.lot_id AND u.basis = 'unknown')
		GROUP BY bl.lot_id
	) n
	LEFT JOIN (
		SELECT rl.lot_id, sum(rl.amount) AS held FROM stock_row_lots rl WHERE rl.lot_id IS NOT NULL GROUP BY rl.lot_id
	) h ON h.lot_id = n.lot_id
	WHERE NOT COALESCE(stock_amounts_equal(n.net, COALESCE(h.held, 0)), false)
$$;
