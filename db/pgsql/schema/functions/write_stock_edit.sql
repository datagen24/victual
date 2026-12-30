CREATE OR REPLACE FUNCTION write_stock_edit(
	p_stock_row_id integer, p_amount double precision, p_price double precision, p_legacy_zero_price integer,
	p_best_before_date date, p_location_id integer, p_shopping_location_id integer, p_opened_date date,
	p_open integer, p_purchased_date date, p_note text, p_opened_amount double precision,
	p_opened_qu_id integer, p_opened_tare double precision, p_opened_measured_at timestamptz
) RETURNS victual_auth.domain_result
LANGUAGE plpgsql VOLATILE SECURITY INVOKER AS $$
DECLARE
	result victual_auth.domain_result;
	edited_id integer;
BEGIN
	IF victual_tracing() THEN
		PERFORM victual_trace('write_stock_edit', 'enter', jsonb_build_object('stock_row_id', p_stock_row_id, 'location_id', p_location_id));
	END IF;

	-- The caller resolved the fields under the product lock. A stored location may be
	-- inactive or null. The price CHECK precedes the location foreign key on an UPDATE.
	IF p_location_id IS NOT NULL AND (p_price IS NULL OR (p_price > '-Infinity' AND p_price < 'Infinity'))
		AND NOT EXISTS (SELECT 1 FROM public.locations WHERE id = p_location_id FOR KEY SHARE) THEN
		result := (false, 'VQ001', '{}'::jsonb, NULL);
	ELSE
		UPDATE public.stock SET amount = p_amount, price = p_price, legacy_zero_price = p_legacy_zero_price,
			best_before_date = p_best_before_date, location_id = p_location_id, shopping_location_id = p_shopping_location_id,
			opened_date = p_opened_date, open = p_open, purchased_date = p_purchased_date, note = p_note,
			opened_amount = p_opened_amount, opened_qu_id = p_opened_qu_id, opened_tare = p_opened_tare,
			opened_measured_at = p_opened_measured_at
		WHERE id = p_stock_row_id RETURNING id INTO STRICT edited_id;
		result := (true, NULL, '{}'::jsonb, to_jsonb(edited_id));
	END IF;

	IF victual_tracing() THEN
		PERFORM victual_trace('write_stock_edit', 'exit', jsonb_build_object('stock_row_id', p_stock_row_id, 'ok', result.ok));
	END IF;
	RETURN result;
END;
$$;
