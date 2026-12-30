-- The point lookup leaves the original TEXT and the missing-row distinction to the caller.
CREATE OR REPLACE FUNCTION product_qu_factor_raw(p_product_id INTEGER, p_from_qu_id INTEGER, p_to_qu_id INTEGER)
RETURNS TABLE (factor TEXT)
LANGUAGE sql STABLE STRICT SECURITY INVOKER AS $$
	SELECT conversion.factor
	FROM public.cache__quantity_unit_conversions_resolved conversion
	WHERE conversion.product_id = p_product_id
		AND conversion.from_qu_id = p_from_qu_id
		AND conversion.to_qu_id = p_to_qu_id
	LIMIT 1;
$$;
