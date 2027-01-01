CREATE OR REPLACE FUNCTION create_quantity_unit_conversion(p_from_qu_id integer, p_to_qu_id integer, p_factor double precision, p_product_id integer)
RETURNS victual_auth.domain_result
LANGUAGE plpgsql VOLATILE SECURITY INVOKER AS $$
DECLARE
	created_id integer;
	inverse_id integer;
	conversion_sequence regclass;
	result victual_auth.domain_result := (true, NULL, '{}'::jsonb, NULL);
BEGIN
	IF victual_tracing() THEN
		PERFORM victual_trace('create_quantity_unit_conversion', 'enter', '{}'::jsonb);
	END IF;

	-- NOT NULL and the positive finite CHECK precede the AFTER trigger's range check.
	IF p_from_qu_id IS NOT NULL AND p_to_qu_id IS NOT NULL
		AND p_factor > 0 AND p_factor < 'Infinity'::double precision THEN
		-- INSERT waits for a product merge's SHARE lock before reading the graph.
		LOCK TABLE public.quantity_unit_conversions IN ROW EXCLUSIVE MODE;
		IF NOT public.quantity_unit_conversion_factor_in_range(p_factor) THEN
			result := (false, 'VQ954', '{}'::jsonb, NULL);
		ELSIF p_from_qu_id <> p_to_qu_id THEN
			-- A self-edge reaches the inverse INSERT's duplicate check.
			result := public.conversion_create_refusal(p_from_qu_id, p_to_qu_id, p_factor, p_product_id);
		END IF;
	END IF;

	IF result.ok THEN
		INSERT INTO public.quantity_unit_conversions (from_qu_id, to_qu_id, factor, product_id)
		VALUES (p_from_qu_id, p_to_qu_id, p_factor, p_product_id)
		RETURNING id INTO created_id;
		result.payload := to_jsonb(created_id);
	ELSE
		-- Each INSERT generates its id and checks for a duplicate conversion
		-- before enforcing its primary key. A restored sequence can hit an existing id.
		conversion_sequence := pg_get_serial_sequence('public.quantity_unit_conversions', 'id');
		created_id := nextval(conversion_sequence);
		PERFORM public.assert_conversion_insert_unique(p_from_qu_id, p_to_qu_id, p_product_id);
		PERFORM 1 FROM public.quantity_unit_conversions WHERE id = created_id FOR KEY SHARE;
		IF FOUND THEN
			INSERT INTO public.quantity_unit_conversions (id, from_qu_id, to_qu_id, factor, product_id)
			VALUES (created_id, p_from_qu_id, p_to_qu_id, p_factor, p_product_id);
		END IF;
		-- The own-factor check runs before the trigger inserts the inverse.
		-- A chain refusal follows both inserts.
		IF result.code <> 'VQ954' THEN
			inverse_id := nextval(conversion_sequence);
			PERFORM public.assert_conversion_insert_unique(p_to_qu_id, p_from_qu_id, p_product_id);
			PERFORM 1 FROM public.quantity_unit_conversions WHERE id = inverse_id FOR KEY SHARE;
			IF FOUND THEN
				INSERT INTO public.quantity_unit_conversions (id, from_qu_id, to_qu_id, factor, product_id)
				VALUES (inverse_id, p_to_qu_id, p_from_qu_id, 1 / p_factor, p_product_id);
			END IF;
		END IF;
	END IF;

	IF victual_tracing() THEN
		PERFORM victual_trace('create_quantity_unit_conversion', 'exit', jsonb_build_object('id', created_id, 'ok', result.ok));
	END IF;
	RETURN result;
END;
$$;
