CREATE OR REPLACE FUNCTION update_conversion_fields(p_id integer, p_fields jsonb)
RETURNS victual_auth.domain_result
LANGUAGE plpgsql VOLATILE SECURITY INVOKER AS $$
DECLARE
	result victual_auth.domain_result := (true, NULL, '{}'::jsonb, 'true'::jsonb);
	candidate public.quantity_unit_conversions;
	current_row public.quantity_unit_conversions;
BEGIN
	IF victual_tracing() THEN
		PERFORM victual_trace('update_conversion_fields', 'enter', jsonb_build_object('id', p_id));
	END IF;

	IF jsonb_typeof(p_fields) IS DISTINCT FROM 'object' OR NOT p_fields ? 'factor' THEN
		RAISE EXCEPTION 'Expected conversion fields including factor' USING ERRCODE = '22023';
	END IF;
	IF EXISTS (SELECT FROM jsonb_each(p_fields) f
		WHERE f.key NOT IN ('factor', 'from_qu_id', 'to_qu_id', 'product_id')
			OR jsonb_typeof(f.value) IN ('array', 'object')) THEN
		RAISE EXCEPTION 'Unknown or nonscalar conversion field' USING ERRCODE = '22023';
	END IF;
	-- UPDATE casts every supplied value before running its triggers.
	candidate := jsonb_populate_record(NULL::public.quantity_unit_conversions, p_fields);

	IF NOT (p_fields ? 'from_qu_id' AND candidate.from_qu_id IS NULL)
		AND NOT (p_fields ? 'to_qu_id' AND candidate.to_qu_id IS NULL)
		AND candidate.factor > 0 AND candidate.factor < 'Infinity'::double precision
		AND NOT public.quantity_unit_conversion_factor_in_range(candidate.factor) THEN
		-- Wait for a merge or concurrent row edit before filling in omitted fields.
		LOCK TABLE public.quantity_unit_conversions IN ROW EXCLUSIVE MODE;
		SELECT * INTO current_row FROM public.quantity_unit_conversions WHERE id = p_id FOR NO KEY UPDATE;
		IF FOUND THEN
			candidate := jsonb_populate_record(current_row, p_fields);
			PERFORM public.assert_conversion_update_unique(p_id, candidate.from_qu_id, candidate.to_qu_id, candidate.product_id);
			result := (false, 'VQ954', '{}'::jsonb, NULL);
		END IF;
	ELSE
		UPDATE public.quantity_unit_conversions
		SET factor = candidate.factor,
			from_qu_id = CASE WHEN p_fields ? 'from_qu_id' THEN candidate.from_qu_id ELSE from_qu_id END,
			to_qu_id = CASE WHEN p_fields ? 'to_qu_id' THEN candidate.to_qu_id ELSE to_qu_id END,
			product_id = CASE WHEN p_fields ? 'product_id' THEN candidate.product_id ELSE product_id END
		WHERE id = p_id;
	END IF;

	IF victual_tracing() THEN
		PERFORM victual_trace('update_conversion_fields', 'exit', jsonb_build_object('id', p_id, 'ok', result.ok));
	END IF;
	RETURN result;
END;
$$;
