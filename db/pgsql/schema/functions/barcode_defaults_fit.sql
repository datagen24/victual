-- @depends: resolve_conversion_with_defaults
-- Project the trigger's inserts in order. NULL tests the usual defaults.
-- An offer always adds the product's purchase pair, even when it overrides
-- a global route. Each new pair can make a later default unnecessary.
CREATE OR REPLACE FUNCTION barcode_defaults_fit(p_product integer, p_purchase integer, p_stock integer,
	p_consume integer, p_price integer, p_offer double precision)
RETURNS boolean LANGUAGE plpgsql STABLE SECURITY INVOKER AS $$
DECLARE
	reachable integer[];
	source_unit integer;
	defaults integer[] := '{}';
	purchase_factor double precision;
	fits boolean;
BEGIN
	SELECT array_agg(to_qu_id) INTO reachable FROM public.quantity_unit_conversions_resolved
	WHERE product_id = p_product AND from_qu_id = p_stock;

	FOREACH source_unit IN ARRAY ARRAY[p_purchase, p_consume, p_price] LOOP
		CONTINUE WHEN source_unit IS NULL OR source_unit = p_stock;
		IF source_unit = p_purchase AND p_offer IS NOT NULL AND purchase_factor IS NULL THEN
			purchase_factor := p_offer;
		ELSIF source_unit = ANY(reachable) THEN
			CONTINUE;
		ELSE
			defaults := array_append(defaults, source_unit);
		END IF;

		-- The cache stores the text round trip of each affected factor.
		SELECT array_agg(to_qu_id) FILTER (WHERE from_qu_id = p_stock),
			bool_and(public.quantity_unit_conversion_factor_in_range(factor::text::double precision))
		INTO reachable, fits
		FROM public.resolve_conversion_with_defaults(NULL, CASE WHEN purchase_factor IS NOT NULL THEN p_purchase END,
			p_stock, purchase_factor, p_product, 1 / purchase_factor, defaults)
		WHERE product_id = p_product
			AND (path LIKE '%/' || source_unit::text || '/%' OR path LIKE '%/' || p_stock::text || '/%');
		IF NOT fits THEN
			RETURN false;
		END IF;
	END LOOP;
	RETURN true;
EXCEPTION WHEN numeric_value_out_of_range THEN
	RETURN false;
END;
$$;
