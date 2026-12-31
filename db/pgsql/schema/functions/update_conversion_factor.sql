CREATE OR REPLACE FUNCTION update_conversion_factor(p_id integer, p_factor double precision)
RETURNS victual_auth.domain_result
LANGUAGE plpgsql VOLATILE SECURITY INVOKER AS $$
DECLARE
	result victual_auth.domain_result := (true, NULL, '{}'::jsonb, 'true'::jsonb);
	conversion record;
BEGIN
	IF victual_tracing() THEN
		PERFORM victual_trace('update_conversion_factor', 'enter', jsonb_build_object('id', p_id));
	END IF;

	-- NOT NULL and the positive finite CHECK precede the AFTER trigger's range check.
	IF p_factor > 0 AND p_factor < 'Infinity'::double precision AND NOT public.quantity_unit_conversion_factor_in_range(p_factor) THEN
		-- Match UPDATE's table lock before reading the row. A product merge
		-- can hold SHARE while deciding which conversions to remove (#930).
		LOCK TABLE public.quantity_unit_conversions IN ROW EXCLUSIVE MODE;
		SELECT from_qu_id, to_qu_id, product_id INTO conversion
		FROM public.quantity_unit_conversions WHERE id = p_id FOR NO KEY UPDATE;
		IF FOUND THEN
			-- The BEFORE UPDATE trigger checks for duplicate conversions first.
			PERFORM public.assert_conversion_update_unique(p_id, conversion.from_qu_id, conversion.to_qu_id, conversion.product_id);
			result := (false, 'VQ954', '{}'::jsonb, NULL);
		END IF;
	ELSE
		UPDATE public.quantity_unit_conversions SET factor = p_factor WHERE id = p_id;
	END IF;

	IF victual_tracing() THEN
		PERFORM victual_trace('update_conversion_factor', 'exit', jsonb_build_object('id', p_id, 'ok', result.ok));
	END IF;
	RETURN result;
END;
$$;
