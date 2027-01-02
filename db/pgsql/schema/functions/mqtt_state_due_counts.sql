CREATE OR REPLACE FUNCTION mqtt_state_due_counts(p_today DATE, p_due_through DATE)
RETURNS TABLE (due_soon BIGINT, expired BIGINT)
LANGUAGE sql STABLE SECURITY INVOKER AS $$
	SELECT COUNT(DISTINCT product_id) FILTER (WHERE best_before_date BETWEEN p_today AND p_due_through),
		COUNT(DISTINCT product_id) FILTER (WHERE best_before_date < p_today AND due_type = 2)
	FROM public.mqtt_state_stock_dates;
$$;

GRANT EXECUTE ON FUNCTION mqtt_state_due_counts(DATE, DATE) TO {{role:mqtt_publisher}};
