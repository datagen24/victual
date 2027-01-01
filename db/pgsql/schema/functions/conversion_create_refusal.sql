CREATE OR REPLACE FUNCTION conversion_create_refusal(p_from_qu_id integer, p_to_qu_id integer,
	p_factor double precision, p_product_id integer)
RETURNS victual_auth.domain_result
LANGUAGE plpgsql VOLATILE SECURITY INVOKER AS $$
BEGIN
	PERFORM public.lock_conversion_creation_paths(p_from_qu_id, p_to_qu_id, NULL, NULL);

	-- A duplicate in either direction must reach the native insert. Its
	-- trigger decides which check fails and how many ids are consumed.
	IF EXISTS (
		SELECT FROM public.quantity_unit_conversions
		WHERE (from_qu_id, to_qu_id) IN ((p_from_qu_id, p_to_qu_id), (p_to_qu_id, p_from_qu_id))
			AND COALESCE(product_id, 0) = COALESCE(p_product_id, 0)
	) THEN
		RETURN (true, NULL::text, '{}'::jsonb, 'true'::jsonb)::victual_auth.domain_result;
	END IF;

	RETURN public.check_conversion_ranges(p_from_qu_id, p_to_qu_id, NULL, ARRAY[]::integer[], p_factor, p_product_id);
END;
$$;
