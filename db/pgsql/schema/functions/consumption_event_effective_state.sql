-- ADR-0041 rule 8. A stored partial undo can change again when a booking is undone or deleted.
CREATE OR REPLACE FUNCTION consumption_event_effective_state(p_state TEXT, p_reason TEXT, p_transaction_id TEXT)
RETURNS TABLE (effective_state TEXT, effective_reason TEXT)
LANGUAGE sql STABLE SECURITY INVOKER ROWS 1 AS $$
	WITH target AS (
		SELECT CASE WHEN p_state = 'booked' OR (p_state = 'needs_review' AND p_reason = 'partially_undone')
			THEN p_transaction_id END AS transaction_id
	)
	SELECT p_state, p_reason FROM target WHERE transaction_id IS NULL
	UNION ALL
	SELECT CASE WHEN remaining = total THEN 'booked' WHEN remaining = 0 THEN 'undone' ELSE 'needs_review' END,
		CASE WHEN remaining > 0 AND remaining < total THEN 'partially_undone' END
	FROM target
	CROSS JOIN LATERAL (
		SELECT count(*) AS total, count(*) FILTER (WHERE undone = 0) AS remaining
		FROM public.stock_log WHERE stock_log.transaction_id = target.transaction_id
	) bookings
	WHERE target.transaction_id IS NOT NULL;
$$;
