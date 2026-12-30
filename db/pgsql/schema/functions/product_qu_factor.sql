-- Looks up a product's resolved conversion without choosing a fallback for the caller.
CREATE OR REPLACE FUNCTION product_qu_factor(p_product_id INTEGER, p_from_qu_id INTEGER, p_to_qu_id INTEGER)
RETURNS DOUBLE PRECISION
LANGUAGE plpgsql STABLE STRICT SECURITY INVOKER AS $$
DECLARE
	cached_factor TEXT;
BEGIN
	SELECT factor INTO cached_factor
	FROM public.cache__quantity_unit_conversions_resolved
	WHERE product_id = p_product_id
		AND from_qu_id = p_from_qu_id
		AND to_qu_id = p_to_qu_id
	LIMIT 1;

	-- The SQLite importer copies the cache's TEXT values. Accept the decimal forms the
	-- PHP callers accepted, including scientific notation and surrounding whitespace.
	IF cached_factor IS NULL OR cached_factor COLLATE "C" !~ '^[[:space:]]*[+-]?([0-9]+([.][0-9]*)?|[.][0-9]+)([eE][+-]?[0-9]+)?[[:space:]]*$' THEN
		RETURN NULL;
	END IF;

	BEGIN
		-- Match 0316's conversion to double precision.
		RETURN cached_factor::DOUBLE PRECISION;
	EXCEPTION WHEN numeric_value_out_of_range THEN
		RETURN NULL;
	END;
END;
$$;
