CREATE OR REPLACE FUNCTION apply_barcode_conversion_defaults(p_product integer, p_factor double precision)
RETURNS victual_auth.domain_result LANGUAGE plpgsql VOLATILE SECURITY INVOKER AS $$
DECLARE
	units record;
	source_unit integer;
	pair_factor double precision;
	use_offer boolean := false;
	result victual_auth.domain_result := (true, NULL, '{}'::jsonb, 'true'::jsonb);
	affected_paths text[];
	cache_sequence regclass;
	cache_id integer;
	cache_rows bigint;
BEGIN
	IF victual_tracing() THEN
		PERFORM victual_trace('apply_barcode_conversion_defaults', 'enter', jsonb_build_object('id', p_product));
	END IF;

	SELECT qu_id_purchase AS purchase, qu_id_stock AS stock, qu_id_consume AS consume, qu_id_price AS price
	INTO STRICT units FROM public.products WHERE id = p_product FOR NO KEY UPDATE;
	-- Even a product with one unit caches its global routes when the
	-- deferred triggers run. Wait for their writers before that rebuild.
	PERFORM public.lock_conversion_creation_paths(units.purchase, units.stock,
		COALESCE(units.consume, units.stock), COALESCE(units.price, units.purchase));
	-- An offer may override a global route. A product-specific purchase
	-- pair already written by another operation retains its factor.
	IF units.purchase <> units.stock AND public.quantity_unit_conversion_factor_in_range(p_factor)
		AND NOT EXISTS (SELECT FROM public.quantity_unit_conversions WHERE product_id = p_product
			AND (from_qu_id, to_qu_id) IN ((units.purchase, units.stock), (units.stock, units.purchase)))
		AND NOT public.barcode_defaults_fit(p_product, units.purchase, units.stock, units.consume, units.price, NULL) THEN
		use_offer := public.barcode_defaults_fit(p_product, units.purchase, units.stock, units.consume, units.price, p_factor);
	END IF;

	FOREACH source_unit IN ARRAY ARRAY[units.purchase, units.consume, units.price] LOOP
		CONTINUE WHEN source_unit IS NULL OR source_unit = units.stock;
		IF use_offer AND source_unit = units.purchase THEN
			pair_factor := p_factor;
			use_offer := false;
		ELSIF EXISTS (SELECT FROM public.quantity_unit_conversions_resolved
			WHERE product_id = p_product AND from_qu_id = units.stock AND to_qu_id = source_unit) THEN
			CONTINUE;
		ELSE
			pair_factor := 1;
		END IF;
		result := public.create_quantity_unit_conversion(source_unit, units.stock, pair_factor, p_product);
		EXIT WHEN result.ok IS NOT TRUE OR result.code IS NOT NULL OR result.context IS DISTINCT FROM '{}'::jsonb;
		-- Only a successful creation returning its row id can become a boolean success.
		SELECT 'true'::jsonb INTO result.payload FROM public.quantity_unit_conversions
		WHERE product_id = p_product AND from_qu_id = source_unit AND to_qu_id = units.stock AND id::text = result.payload::text;
		EXIT WHEN result.payload IS NULL;
	END LOOP;

	-- The ordinary trigger inserts its cache rows before checking for a named
	-- range refusal. Creation has already reserved the two conversion ids.
	-- Preserve each cache identity and the first occupied id the refresh would hit.
	-- A VQ955 can occur in the resolver (no rows) or when reading the rounded
	-- factor text back from the cache (all rows). Only catch the former here.
	IF result.ok IS FALSE AND result.code IN ('VQ952', 'VQ953', 'VQ955') THEN
		LOCK TABLE public.cache__quantity_unit_conversions_resolved IN ROW EXCLUSIVE MODE;
		affected_paths := ARRAY['%/' || source_unit || '/%', '%/' || units.stock || '/%'];
		cache_sequence := pg_get_serial_sequence('public.cache__quantity_unit_conversions_resolved', 'id');
		BEGIN
			SELECT count(*) INTO cache_rows
			FROM public.resolve_conversion_change(ARRAY[]::integer[], source_unit, units.stock,
				pair_factor, p_product, 1 / pair_factor) WHERE path LIKE ANY(affected_paths);
		EXCEPTION WHEN numeric_value_out_of_range THEN
			IF result.code <> 'VQ955' THEN
				RAISE;
			END IF;
			cache_rows := 0;
		END;
		WHILE cache_rows > 0 LOOP
			cache_rows := cache_rows - 1;
			cache_id := nextval(cache_sequence);
			PERFORM FROM public.cache__quantity_unit_conversions_resolved
			WHERE id = cache_id AND (path LIKE ANY(affected_paths)) IS NOT TRUE FOR KEY SHARE;
			IF FOUND THEN
				-- A retained row wins the native primary-key check. A path the
				-- refresh deletes can reuse its id.
				INSERT INTO public.cache__quantity_unit_conversions_resolved (id) VALUES (cache_id);
			END IF;
		END LOOP;
	END IF;
	IF victual_tracing() THEN
		PERFORM victual_trace('apply_barcode_conversion_defaults', 'exit', jsonb_build_object('id', p_product, 'ok', result.ok));
	END IF;
	RETURN result;
END;
$$;
