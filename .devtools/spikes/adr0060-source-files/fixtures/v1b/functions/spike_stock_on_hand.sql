-- @owner: {{role:stock_owner}}
-- Version 1b. The body changes and the signature does not, so the pass replaces it in place.
CREATE OR REPLACE FUNCTION public.spike_stock_on_hand(p_product_id INTEGER)
RETURNS NUMERIC
LANGUAGE sql STABLE SECURITY DEFINER
SET search_path = pg_catalog, pg_temp
AS $$
	SELECT coalesce(sum(s.amount), 0)::numeric FROM public.stock AS s WHERE s.product_id = p_product_id AND s.amount > 0
$$;
REVOKE ALL ON FUNCTION public.spike_stock_on_hand(INTEGER) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION public.spike_stock_on_hand(INTEGER) TO {{role:app}};
COMMENT ON FUNCTION public.spike_stock_on_hand(INTEGER) IS 'ADR-0060 spike, version 1b';
