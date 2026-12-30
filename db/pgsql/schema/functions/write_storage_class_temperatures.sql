CREATE OR REPLACE FUNCTION write_storage_class_temperatures(
	p_id integer, p_min_temp_c numeric, p_max_temp_c numeric, p_name text,
	p_sort_order integer, p_active smallint, p_treats_as_freezer smallint,
	set_min boolean, set_max boolean, set_name boolean, set_sort boolean, set_active boolean, set_freezer boolean
) RETURNS victual_auth.domain_result
LANGUAGE plpgsql VOLATILE SECURITY INVOKER AS $$
DECLARE
	result victual_auth.domain_result := (true, NULL, '{}'::jsonb, 'true'::jsonb);
	invalid_column text;
	target_columns text;
	parameters text;
	statement text;
	created_id integer;
BEGIN
	IF victual_tracing() THEN
		PERFORM victual_trace('write_storage_class_temperatures', 'enter', jsonb_build_object('id', p_id));
	END IF;

	-- Argument casts have already checked every supplied type. Leave NOT NULL and
	-- the earlier active CHECK to the write. The two temperature CHECKs run in
	-- name order, before the freezer flag CHECK and the unique index on name.
	IF (NOT set_name AND p_id IS NOT NULL OR set_name AND p_name IS NOT NULL)
		AND (NOT set_sort OR p_sort_order IS NOT NULL)
		AND (NOT set_active OR p_active IN (0, 1))
		AND (NOT set_freezer OR p_treats_as_freezer IS NOT NULL) THEN
		IF set_max AND NOT (p_max_temp_c > '-Infinity' AND p_max_temp_c < 'Infinity') THEN
			invalid_column := 'max_temp_c';
		ELSIF set_min AND NOT (p_min_temp_c > '-Infinity' AND p_min_temp_c < 'Infinity') THEN
			invalid_column := 'min_temp_c';
		END IF;
	END IF;

	IF invalid_column IS NOT NULL THEN
		-- UPDATE checks its candidate before waiting for a tuple lock. A delete
		-- in progress still exposes the row. A committed delete means zero rows.
		IF p_id IS NULL OR EXISTS (SELECT FROM public.storage_classes WHERE id = p_id) THEN
			result := (false, 'VQ003', jsonb_build_object('column', invalid_column), NULL);
		END IF;
	ELSE
		-- Only these fixed column names and parameter positions become SQL. Keeping
		-- the original target list preserves INSERT defaults and UPDATE OF triggers.
		SELECT string_agg(col, ', ' ORDER BY pos), string_agg('$' || pos, ', ' ORDER BY pos)
		INTO target_columns, parameters
		FROM (VALUES (1, 'min_temp_c', set_min), (2, 'max_temp_c', set_max), (3, 'name', set_name),
			(4, 'sort_order', set_sort), (5, 'active', set_active), (6, 'treats_as_freezer', set_freezer)
		) AS fields(pos, col, supplied) WHERE supplied;

		IF p_id IS NULL THEN
			IF target_columns IS NULL THEN
				statement := 'INSERT INTO public.storage_classes DEFAULT VALUES RETURNING id';
			ELSE
				statement := format('INSERT INTO public.storage_classes (%s) VALUES (%s) RETURNING id', target_columns, parameters);
			END IF;
			EXECUTE statement INTO STRICT created_id USING p_min_temp_c, p_max_temp_c, p_name, p_sort_order, p_active, p_treats_as_freezer;
			result.payload := to_jsonb(created_id);
		ELSIF target_columns IS NOT NULL THEN
			statement := format('UPDATE public.storage_classes SET (%s) = ROW(%s) WHERE id = $7', target_columns, parameters);
			EXECUTE statement USING p_min_temp_c, p_max_temp_c, p_name, p_sort_order, p_active, p_treats_as_freezer, p_id;
		END IF;
	END IF;

	IF victual_tracing() THEN
		PERFORM victual_trace('write_storage_class_temperatures', 'exit', jsonb_build_object('id', p_id, 'ok', result.ok));
	END IF;
	RETURN result;
END;
$$;
