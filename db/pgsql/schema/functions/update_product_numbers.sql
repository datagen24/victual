CREATE OR REPLACE FUNCTION update_product_numbers(p_id integer, p_fields jsonb)
RETURNS victual_auth.domain_result
LANGUAGE plpgsql VOLATILE SECURITY INVOKER AS $$
DECLARE
	result victual_auth.domain_result := (true, NULL, '{}'::jsonb, 'true'::jsonb);
	field record;
	amount double precision;
	amounts double precision[] := '{}';
	text_values text[] := '{}';
	assignments text[] := '{}';
	invalid_column text;
	required_is_null boolean := false;
	parent_id integer;
BEGIN
	IF victual_tracing() THEN
		PERFORM victual_trace('update_product_numbers', 'enter', jsonb_build_object('id', p_id));
	END IF;

	IF jsonb_typeof(p_fields) IS DISTINCT FROM 'object' THEN
		RAISE EXCEPTION 'Expected product numeric fields' USING ERRCODE = '22023';
	END IF;

	-- Cast all supplied values before deciding a refusal. PostgreSQL evaluates
	-- the finite CHECKs in constraint-name order after checking NOT NULL.
	FOR field IN SELECT key, value
		FROM jsonb_each_text(p_fields) ORDER BY key COLLATE "C"
	LOOP
		IF field.key IN ('name', 'description', 'picture_file_name') THEN
			IF jsonb_typeof(p_fields -> field.key) IN ('array', 'object') THEN
				RAISE EXCEPTION 'Expected scalar product text' USING ERRCODE = '22023';
			END IF;
			text_values := array_append(text_values, field.value);
			assignments := array_append(assignments, format('%I = $3[%s]', field.key, cardinality(text_values)));
			required_is_null := required_is_null OR (field.key = 'name' AND field.value IS NULL);
			CONTINUE;
		END IF;
		IF field.key NOT IN ('calories', 'min_stock_amount', 'quick_consume_amount', 'quick_open_amount', 'quick_refill_amount', 'tare_weight') THEN
			RAISE EXCEPTION 'Unknown product numeric field' USING ERRCODE = '22023';
		END IF;
		amount := field.value::double precision;
		amounts := array_append(amounts, amount);
		assignments := array_append(assignments, format('%I = $1[%s]', field.key, cardinality(amounts)));
		IF amount IS NULL AND field.key <> 'calories' THEN
			required_is_null := true;
		ELSIF invalid_column IS NULL AND NOT (amount > '-Infinity' AND amount < 'Infinity') THEN
			invalid_column := field.key;
		END IF;
	END LOOP;

	IF cardinality(text_values) > 0 AND cardinality(amounts) = 0 THEN
		RAISE EXCEPTION 'Expected a product numeric field' USING ERRCODE = '22023';
	END IF;

	IF invalid_column IS NOT NULL AND NOT required_is_null THEN
		-- Acquire the same row lock as UPDATE before checking the current parent.
		-- Targeting the unique name also conflicts with a concurrent KEY SHARE.
		IF p_fields ? 'name' THEN
			SELECT parent_product_id INTO parent_id FROM public.products WHERE id = p_id FOR UPDATE;
		ELSE
			SELECT parent_product_id INTO parent_id FROM public.products WHERE id = p_id FOR NO KEY UPDATE;
		END IF;
		IF FOUND THEN
			PERFORM public.assert_product_nesting_level(p_id, parent_id);
			result := (false, 'VQ003', jsonb_build_object('column', invalid_column), NULL);
		END IF;
	ELSIF cardinality(assignments) > 0 THEN
		-- Preserve the target list so UPDATE OF triggers see only changed fields.
		EXECUTE 'UPDATE public.products SET ' || array_to_string(assignments, ', ') || ' WHERE id = $2'
			USING amounts, p_id, text_values;
	END IF;

	IF victual_tracing() THEN
		PERFORM victual_trace('update_product_numbers', 'exit', jsonb_build_object('id', p_id, 'ok', result.ok));
	END IF;
	RETURN result;
END;
$$;
