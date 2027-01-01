-- @depends: check_conversion_ranges
CREATE OR REPLACE FUNCTION conversion_range_refusal(a integer, b integer, p_products integer[], p_excluded_ids integer[])
RETURNS victual_auth.domain_result
LANGUAGE sql STABLE SECURITY INVOKER AS $$
	SELECT public.check_conversion_ranges(a, b, p_products, p_excluded_ids, NULL, NULL);
$$;
