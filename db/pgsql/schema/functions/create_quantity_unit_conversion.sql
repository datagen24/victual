CREATE OR REPLACE FUNCTION create_quantity_unit_conversion(p_from_qu_id integer, p_to_qu_id integer, p_factor double precision, p_product_id integer)
RETURNS victual_auth.domain_result
LANGUAGE plpgsql VOLATILE SECURITY INVOKER AS $$
DECLARE
	created_id integer;
	result victual_auth.domain_result;
BEGIN
	IF victual_tracing() THEN
		PERFORM victual_trace('create_quantity_unit_conversion', 'enter', '{}'::jsonb);
	END IF;

	-- NOT NULL and the positive finite CHECK precede the AFTER trigger's range check.
	IF p_from_qu_id IS NOT NULL AND p_to_qu_id IS NOT NULL
		AND p_factor > 0 AND p_factor < 'Infinity'::double precision
		AND NOT public.quantity_unit_conversion_factor_in_range(p_factor) THEN
		-- INSERT waits for a product merge's SHARE lock before generating the id
		-- and running the BEFORE INSERT duplicate check.
		LOCK TABLE public.quantity_unit_conversions IN ROW EXCLUSIVE MODE;
		created_id := nextval(pg_get_serial_sequence('public.quantity_unit_conversions', 'id'));
		PERFORM public.assert_conversion_insert_unique(p_from_qu_id, p_to_qu_id, p_product_id);

		-- A restored sequence can name an existing row. Preserve the primary key
		-- violation, which precedes the AFTER trigger. Reuse the allocated id.
		PERFORM 1 FROM public.quantity_unit_conversions WHERE id = created_id FOR KEY SHARE;
		IF FOUND THEN
			INSERT INTO public.quantity_unit_conversions (id, from_qu_id, to_qu_id, factor, product_id)
			VALUES (created_id, p_from_qu_id, p_to_qu_id, p_factor, p_product_id);
		END IF;
		result := (false, 'VQ954', '{}'::jsonb, NULL);
	ELSE
		INSERT INTO public.quantity_unit_conversions (from_qu_id, to_qu_id, factor, product_id)
		VALUES (p_from_qu_id, p_to_qu_id, p_factor, p_product_id)
		RETURNING id INTO created_id;
		result := (true, NULL, '{}'::jsonb, to_jsonb(created_id));
	END IF;

	IF victual_tracing() THEN
		PERFORM victual_trace('create_quantity_unit_conversion', 'exit', jsonb_build_object('id', created_id, 'ok', result.ok));
	END IF;
	RETURN result;
END;
$$;
