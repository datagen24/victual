-- @depends: resolve_conversion_change
-- Check paths through a or b after replacing the excluded rows with the
-- proposed conversion. A trigger passes NULL exclusions to check its cache.
CREATE OR REPLACE FUNCTION check_conversion_change(a integer, b integer, p_products integer[], p_excluded_ids integer[],
	p_from integer, p_to integer, p_factor double precision, p_product_id integer, p_inverse_factor double precision)
RETURNS victual_auth.domain_result
LANGUAGE plpgsql STABLE SECURITY INVOKER AS $$
DECLARE
	offender record;
	projected record;
	has_projected boolean := false;
	result victual_auth.domain_result := (true, NULL, '{}'::jsonb, 'true'::jsonb);
BEGIN
	-- Arithmetic failure during the cache insert precedes the global check.
	-- A named product error, however, comes after any global error.
	IF p_excluded_ids IS NOT NULL THEN
		SELECT from_qu_name, to_qu_name, product_id INTO projected
		FROM public.resolve_conversion_change(p_excluded_ids, p_from, p_to, p_factor, p_product_id, p_inverse_factor)
		WHERE (path LIKE '%/' || a::text || '/%' OR path LIKE '%/' || b::text || '/%'
			OR product_id IN (SELECT unnest(p_products)))
			-- The cache stores factor::text using the current extra_float_digits.
			AND NOT public.quantity_unit_conversion_factor_in_range(factor::text::double precision)
		ORDER BY product_id NULLS FIRST, from_qu_id, to_qu_id
		LIMIT 1;
		has_projected := FOUND;
	END IF;

	-- The resolver evaluates a chain of global conversions only for a product that uses its units,
	-- and whether it does so for any other is up to the query plan. So the closure of the global
	-- conversions through a or b is evaluated here on its own, the way the resolver's
	-- default_closure builds it (db/pgsql/baseline/03_views_group2.sql), whether or not a product
	-- uses those units yet.
	WITH RECURSIVE
	default_conversions(from_qu_id, to_qu_id, factor) AS (
		SELECT from_qu_id, to_qu_id, factor FROM public.quantity_unit_conversions
		WHERE product_id IS NULL AND (p_excluded_ids IS NULL OR (id = ANY(p_excluded_ids)) IS NOT TRUE)

		UNION ALL
		SELECT p_from, p_to, p_factor WHERE p_factor IS NOT NULL AND p_product_id IS NULL
		UNION ALL
		SELECT p_to, p_from, p_inverse_factor WHERE p_inverse_factor IS NOT NULL AND p_product_id IS NULL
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
	JOIN public.quantity_units f ON f.id = dc.from_qu_id
	JOIN public.quantity_units t ON t.id = dc.to_qu_id
	WHERE (dc.path LIKE '%/' || a::text || '/%' OR dc.path LIKE '%/' || b::text || '/%')
		AND NOT public.quantity_unit_conversion_factor_in_range(dc.factor)
	ORDER BY dc.depth, dc.from_qu_id, dc.to_qu_id
	LIMIT 1;

	IF NOT FOUND THEN
		IF p_excluded_ids IS NULL THEN
			SELECT from_qu_name, to_qu_name, product_id INTO offender
			FROM public.cache__quantity_unit_conversions_resolved
			WHERE (path LIKE '%/' || a::text || '/%' OR path LIKE '%/' || b::text || '/%'
				OR product_id IN (SELECT unnest(p_products)))
				AND NOT public.quantity_unit_conversion_factor_in_range(factor::double precision)
			ORDER BY product_id NULLS FIRST, from_qu_id, to_qu_id
			LIMIT 1;
			IF NOT FOUND THEN
				RETURN result;
			END IF;
		ELSIF has_projected THEN
			offender := projected;
		ELSE
			RETURN result;
		END IF;
	END IF;

	-- The API reads the first line of the diagnostic. Quote a multiline name
	-- as a JSON string so its line breaks and any literal backslashes survive.
	IF strpos(offender.from_qu_name, chr(10)) > 0 THEN
		offender.from_qu_name := to_json(offender.from_qu_name)::text;
	END IF;
	IF strpos(offender.to_qu_name, chr(10)) > 0 THEN
		offender.to_qu_name := to_json(offender.to_qu_name)::text;
	END IF;
	result := (false, 'VQ952', jsonb_build_object('from_unit', COALESCE(offender.from_qu_name, '?'),
		'to_unit', COALESCE(offender.to_qu_name, '?')), NULL);
	IF offender.product_id IS NOT NULL THEN
		result.code := 'VQ953';
		result.context := result.context || jsonb_build_object('product_id', offender.product_id);
	END IF;
	RETURN result;
EXCEPTION WHEN numeric_value_out_of_range THEN
	result := (false, 'VQ955', '{}'::jsonb, NULL);
	RETURN result;
END;
$$;
