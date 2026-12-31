-- Refresh paths through a or b, plus all paths for the products of a disjoint move.
-- Apply the same selection to the rows removed, their replacements and the range check.
CREATE OR REPLACE FUNCTION refresh_conversion_paths(a INTEGER, b INTEGER, p_products INTEGER[]) RETURNS VOID AS $$
DECLARE
	offender RECORD;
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

	-- The resolver evaluates a chain of global conversions only for a product that uses its units,
	-- and whether it does so for any other is up to the query plan. So the closure of the global
	-- conversions through a or b is evaluated here on its own, the way the resolver's
	-- default_closure builds it (db/pgsql/baseline/03_views_group2.sql), whether or not a product
	-- uses those units yet.
	BEGIN
		WITH RECURSIVE
		default_conversions(from_qu_id, to_qu_id, factor) AS (
			SELECT from_qu_id, to_qu_id, factor FROM quantity_unit_conversions WHERE product_id IS NULL
		),
		default_closure(depth, from_qu_id, to_qu_id, factor, path) AS (
			SELECT 1, from_qu_id, to_qu_id, factor, '/' || from_qu_id::text || '/' || to_qu_id::text || '/'
			FROM default_conversions
			UNION
			SELECT c.depth + 1, c.from_qu_id, s.to_qu_id, c.factor * s.factor, c.path || s.to_qu_id::text || '/'
			FROM default_closure c
			JOIN default_conversions s ON c.to_qu_id = s.from_qu_id
			WHERE c.path NOT LIKE ('%/' || s.to_qu_id::text || '/%')
				AND NOT EXISTS (SELECT 1 FROM default_conversions ci WHERE ci.from_qu_id = c.from_qu_id AND ci.to_qu_id = s.to_qu_id)
		)
		SELECT f.name AS from_qu_name, t.name AS to_qu_name, NULL::integer AS product_id INTO offender
		FROM default_closure dc
		JOIN quantity_units f ON f.id = dc.from_qu_id
		JOIN quantity_units t ON t.id = dc.to_qu_id
		WHERE (dc.path LIKE '%/' || a::text || '/%' OR dc.path LIKE '%/' || b::text || '/%')
			AND NOT quantity_unit_conversion_factor_in_range(dc.factor)
		ORDER BY dc.depth, dc.from_qu_id, dc.to_qu_id
		LIMIT 1;
	EXCEPTION WHEN numeric_value_out_of_range THEN
		PERFORM raise_quantity_unit_conversion_out_of_range('a conversion it is chained with');
	END;

	IF NOT FOUND THEN
		SELECT from_qu_name, to_qu_name, product_id INTO offender
		FROM cache__quantity_unit_conversions_resolved
		WHERE (path LIKE '%/' || a::text || '/%' OR path LIKE '%/' || b::text || '/%'
			OR product_id IN (SELECT unnest(p_products)))
			AND NOT quantity_unit_conversion_factor_in_range(factor::double precision)
		ORDER BY product_id NULLS FIRST, from_qu_id, to_qu_id
		LIMIT 1;
	END IF;

	IF FOUND THEN
		-- The API reads the first line of the diagnostic. Quote a multiline name
		-- as a JSON string so its line breaks and any literal backslashes survive.
		IF strpos(offender.from_qu_name, chr(10)) > 0 THEN
			offender.from_qu_name := to_json(offender.from_qu_name)::text;
		END IF;
		IF strpos(offender.to_qu_name, chr(10)) > 0 THEN
			offender.to_qu_name := to_json(offender.to_qu_name)::text;
		END IF;
		PERFORM raise_quantity_unit_conversion_out_of_range(
			'the conversion from ' || COALESCE(offender.from_qu_name, '?') || ' to ' || COALESCE(offender.to_qu_name, '?')
			|| CASE WHEN offender.product_id IS NULL THEN '' ELSE ' for product ' || offender.product_id::text END);
	END IF;
END;
$$ LANGUAGE plpgsql;
