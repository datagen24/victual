-- Refresh paths through a or b, plus all paths for the products of a disjoint move.
-- Apply the same selection to the rows removed, their replacements and the range check.
CREATE OR REPLACE FUNCTION refresh_conversion_paths(a INTEGER, b INTEGER, p_products INTEGER[]) RETURNS VOID AS $$
DECLARE
	result victual_auth.domain_result;
BEGIN
	DELETE FROM cache__quantity_unit_conversions_resolved
	WHERE path LIKE '%/' || a::text || '/%'
		OR path LIKE '%/' || b::text || '/%'
		OR product_id IN (SELECT unnest(p_products));

	BEGIN
		INSERT INTO cache__quantity_unit_conversions_resolved
			(product_id, from_qu_id, from_qu_name, from_qu_name_plural, to_qu_id, to_qu_name, to_qu_name_plural, factor, path)
		SELECT product_id, from_qu_id, from_qu_name, from_qu_name_plural, to_qu_id, to_qu_name, to_qu_name_plural, factor::text, path
		FROM quantity_unit_conversions_resolved
		WHERE path LIKE '%/' || a::text || '/%'
			OR path LIKE '%/' || b::text || '/%'
			OR product_id IN (SELECT unnest(p_products));
	EXCEPTION WHEN numeric_value_out_of_range THEN
		PERFORM raise_quantity_unit_conversion_out_of_range('a conversion it is chained with');
	END;

	-- Direct writes and callers that still rely on the trigger keep its diagnostic.
	result := public.conversion_range_refusal(a, b, p_products, NULL);
	IF NOT result.ok THEN
		PERFORM raise_quantity_unit_conversion_out_of_range(
			CASE WHEN result.code = 'VQ955' THEN 'a conversion it is chained with'
			ELSE 'the conversion from ' || (result.context->>'from_unit') || ' to ' || (result.context->>'to_unit')
				|| COALESCE(' for product ' || (result.context->>'product_id'), '')
			END);
	END IF;
END;
$$ LANGUAGE plpgsql;
