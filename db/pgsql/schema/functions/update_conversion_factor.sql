CREATE OR REPLACE FUNCTION update_conversion_factor(p_id integer, p_factor double precision)
RETURNS victual_auth.domain_result
LANGUAGE plpgsql VOLATILE SECURITY INVOKER AS $$
DECLARE
	result victual_auth.domain_result;
BEGIN
	IF victual_tracing() THEN
		PERFORM victual_trace('update_conversion_factor', 'enter', jsonb_build_object('id', p_id));
	END IF;

	result := public.apply_conversion_edit(p_id, NULL, p_factor);

	IF victual_tracing() THEN
		PERFORM victual_trace('update_conversion_factor', 'exit', jsonb_build_object('id', p_id, 'ok', result.ok));
	END IF;
	RETURN result;
END;
$$;
