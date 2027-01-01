CREATE OR REPLACE FUNCTION move_quantity_unit_conversion(p_id integer, p_fields jsonb)
RETURNS victual_auth.domain_result
LANGUAGE plpgsql VOLATILE SECURITY INVOKER AS $$
DECLARE
	result victual_auth.domain_result;
BEGIN
	IF victual_tracing() THEN
		PERFORM victual_trace('move_quantity_unit_conversion', 'enter', jsonb_build_object('id', p_id));
	END IF;

	IF jsonb_typeof(p_fields) IS DISTINCT FROM 'object' OR p_fields ? 'factor' OR p_fields = '{}'::jsonb THEN
		RAISE EXCEPTION 'Expected conversion fields without factor' USING ERRCODE = '22023';
	END IF;
	result := public.apply_conversion_edit(p_id, p_fields, NULL);

	IF victual_tracing() THEN
		PERFORM victual_trace('move_quantity_unit_conversion', 'exit', jsonb_build_object('id', p_id, 'ok', result.ok));
	END IF;
	RETURN result;
END;
$$;
