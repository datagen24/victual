-- @owner: {{role:stock_owner}}
-- Version 2. The result type changes, so CREATE OR REPLACE fails with SQLSTATE 42P13 and the
-- pass drops and recreates the function. This file deliberately has no REVOKE ... FROM
-- PUBLIC: the case shows that the global default privileges of ADR-0060 decision 6 keep
-- PUBLIC out of a recreated function when a file forgets the REVOKE.
CREATE OR REPLACE FUNCTION public.spike_stock_on_hand(p_product_id INTEGER)
RETURNS DOUBLE PRECISION
LANGUAGE sql STABLE SECURITY DEFINER
SET search_path = pg_catalog, pg_temp
AS $$
	SELECT coalesce(sum(s.amount), 0)::double precision FROM public.stock AS s WHERE s.product_id = p_product_id AND s.amount > 0
$$;
GRANT EXECUTE ON FUNCTION public.spike_stock_on_hand(INTEGER) TO {{role:app}};
COMMENT ON FUNCTION public.spike_stock_on_hand(INTEGER) IS 'ADR-0060 spike, version 2';
