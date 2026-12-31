CREATE OR REPLACE FUNCTION create_product_with_numbers(p_fields jsonb) RETURNS victual_auth.domain_result
LANGUAGE plpgsql VOLATILE SECURITY INVOKER AS $$
DECLARE
	candidate public.products;
	nonfinite CONSTANT double precision[] := ARRAY['NaN','Infinity','-Infinity']::double precision[];
	invalid_column text;
	target_columns text;
	source_columns text;
	created_id integer;
	result victual_auth.domain_result;
BEGIN
	IF victual_tracing() THEN
		PERFORM victual_trace('create_product_with_numbers', 'enter', '{}'::jsonb);
	END IF;

	IF jsonb_typeof(p_fields) IS DISTINCT FROM 'object' OR NOT p_fields ?| ARRAY[
		'calories', 'min_stock_amount', 'quick_consume_amount', 'quick_open_amount', 'quick_refill_amount', 'tare_weight'
	] THEN
		RAISE EXCEPTION 'Expected product fields including a numeric column' USING ERRCODE = '22023';
	END IF;

	-- Validate every key before converting values. jsonb_populate_record ignores
	-- unknown keys. Only quoted, checked column names are used to build the INSERT.
	IF EXISTS (SELECT FROM jsonb_each(p_fields) f
		WHERE jsonb_typeof(f.value) IN ('array', 'object')
			OR f.key IN ('id', 'row_created_timestamp', 'import_epoch')
			OR NOT EXISTS (SELECT FROM pg_attribute a WHERE a.attrelid = 'public.products'::regclass
				AND a.attnum > 0 AND NOT a.attisdropped AND a.attname::text = f.key)) THEN
		RAISE EXCEPTION 'Unknown or nonscalar product field' USING ERRCODE = '22023';
	END IF;
	candidate := jsonb_populate_record(NULL::public.products, p_fields);

	-- CHECKs run in constraint-name order, after NOT NULL and before unique and
	-- foreign keys. A flag that fails first leaves its native refusal to INSERT.
	SELECT CASE WHEN finite_check THEN column_name END INTO invalid_column
	FROM (VALUES
		('active', false, candidate.active NOT IN (0, 1)),
		('auto_reprint_stock_label', false, candidate.auto_reprint_stock_label NOT IN (0, 1)),
		('calories', true, candidate.calories = ANY(nonfinite)),
		('default_purchase_price_type', false, candidate.default_purchase_price_type NOT IN (1, 2, 3)),
		('disable_open', false, candidate.disable_open NOT IN (0, 1)),
		('due_type', false, candidate.due_type NOT IN (1, 2)),
		('hide_on_stock_overview', false, candidate.hide_on_stock_overview NOT IN (0, 1)),
		('min_stock_amount', true, candidate.min_stock_amount = ANY(nonfinite)),
		('move_on_open', false, candidate.move_on_open NOT IN (0, 1)),
		('no_own_stock', false, candidate.no_own_stock NOT IN (0, 1)),
		('quick_consume_amount', true, candidate.quick_consume_amount = ANY(nonfinite)),
		('quick_open_amount', true, candidate.quick_open_amount = ANY(nonfinite)),
		('quick_refill_amount', true, candidate.quick_refill_amount = ANY(nonfinite)),
		('should_not_be_frozen', false, candidate.should_not_be_frozen NOT IN (0, 1)),
		('tare_weight', true, candidate.tare_weight = ANY(nonfinite))
	) AS checks(column_name, finite_check, violated)
	WHERE violated ORDER BY column_name COLLATE "C" LIMIT 1;

	IF invalid_column IS NOT NULL AND NOT EXISTS (
		SELECT FROM pg_attribute a WHERE a.attrelid = 'public.products'::regclass
			AND a.attnum > 0 AND NOT a.attisdropped AND a.attnotnull
			AND (p_fields -> a.attname::text = 'null'::jsonb OR
				(NOT p_fields ? a.attname::text AND NOT a.atthasdef AND a.attidentity = ''))
	) THEN
		-- INSERT waits for a conflicting table writer before generating the id
		-- or letting the nesting trigger inspect the committed parentage.
		LOCK TABLE public.products IN ROW EXCLUSIVE MODE;
		IF public.label_current_import_epoch() IS NULL THEN
			-- Keep the default this attempt observed. A concurrent epoch repair
			-- must not change the native NOT NULL refusal into a finite refusal.
			p_fields := p_fields || '{"import_epoch":null}'::jsonb;
		ELSE
			-- Native INSERT generates its id before the BEFORE INSERT nesting
			-- guard. Another product can already name that future id as its parent.
			created_id := nextval(pg_get_serial_sequence('public.products', 'id'));
			PERFORM public.assert_product_nesting_level(created_id, candidate.parent_product_id);
			result := (false, 'VQ003', jsonb_build_object('column', invalid_column), NULL);
		END IF;
	END IF;

	IF result.ok IS NULL THEN
		SELECT string_agg(format('%I', key), ', ' ORDER BY key),
			string_agg(format('($1).%I', key), ', ' ORDER BY key)
		INTO target_columns, source_columns FROM jsonb_object_keys(p_fields) AS fields(key);
		EXECUTE format('INSERT INTO public.products (%s) SELECT %s RETURNING id', target_columns, source_columns)
			INTO STRICT created_id USING candidate;
		result := (true, NULL, '{}'::jsonb, to_jsonb(created_id));
	END IF;

	IF victual_tracing() THEN
		PERFORM victual_trace('create_product_with_numbers', 'exit', jsonb_build_object('id', created_id, 'ok', result.ok));
	END IF;
	RETURN result;
END;
$$;
