-- ADR-0042 section 4. Lead days and as_of are resolved by the caller. All operands
-- are calendar dates or whole days, so the result is independent of the session zone.
CREATE OR REPLACE FUNCTION refill_status(
	p_reorder_date DATE, p_lead_days INTEGER, p_as_of DATE, p_has_open_order BOOLEAN
)
RETURNS TABLE (status TEXT, days_overdue INTEGER, warning_date DATE)
LANGUAGE sql IMMUTABLE SECURITY INVOKER PARALLEL SAFE ROWS 1 AS $$
	SELECT CASE
		WHEN p_has_open_order THEN 'ordered'
		WHEN p_reorder_date IS NULL THEN 'unknown'
		WHEN p_as_of >= p_reorder_date THEN 'due'
		WHEN p_as_of >= estimate.warning_date THEN 'approaching'
		ELSE 'ok'
	END,
		CASE WHEN p_has_open_order IS NOT TRUE AND p_as_of >= p_reorder_date THEN p_as_of - p_reorder_date END,
		estimate.warning_date
	FROM (SELECT p_reorder_date - p_lead_days AS warning_date) estimate;
$$;
