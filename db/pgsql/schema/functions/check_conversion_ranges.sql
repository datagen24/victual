-- @depends: check_conversion_change
CREATE OR REPLACE FUNCTION check_conversion_ranges(a integer, b integer, p_products integer[], p_excluded_ids integer[],
	p_insert_factor double precision, p_insert_product_id integer)
RETURNS victual_auth.domain_result
LANGUAGE plpgsql STABLE SECURITY INVOKER AS $$
DECLARE
	inverse_factor double precision;
BEGIN
	IF p_insert_factor IS NOT NULL AND (p_insert_product_id IS NULL OR (p_excluded_ids IS NOT NULL AND a IS NOT NULL)) THEN
		BEGIN
			inverse_factor := 1 / p_insert_factor;
		EXCEPTION WHEN numeric_value_out_of_range THEN
			RETURN (false, 'VQ955'::text, '{}'::jsonb, NULL::jsonb)::victual_auth.domain_result;
		END;
	END IF;
	RETURN public.check_conversion_change(a, b, p_products, p_excluded_ids, CASE WHEN p_insert_factor IS NOT NULL THEN a END,
		b, p_insert_factor, p_insert_product_id, inverse_factor);
END;
$$;
