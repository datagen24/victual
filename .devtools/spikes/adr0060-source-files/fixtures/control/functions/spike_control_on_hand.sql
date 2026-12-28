-- @owner: {{role:control_owner}}
-- Negative control. The owner role has no global default-privilege revoke, and the file has
-- no REVOKE ... FROM PUBLIC, so PUBLIC can execute the function once it commits. The
-- committed-state check must report that as unsafe.
CREATE OR REPLACE FUNCTION public.spike_control_on_hand(p_product_id INTEGER)
RETURNS NUMERIC
LANGUAGE sql STABLE SECURITY DEFINER
SET search_path = pg_catalog, pg_temp
AS $$
	SELECT coalesce(sum(s.amount), 0)::numeric FROM public.stock AS s WHERE s.product_id = p_product_id
$$;
GRANT EXECUTE ON FUNCTION public.spike_control_on_hand(INTEGER) TO {{role:app}};
