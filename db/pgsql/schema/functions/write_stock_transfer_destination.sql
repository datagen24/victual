CREATE OR REPLACE FUNCTION write_stock_transfer_destination(
	p_stock_row_id integer, p_location_id integer, p_best_before_date date, p_split_amount double precision
)
RETURNS victual_auth.domain_result
LANGUAGE plpgsql VOLATILE SECURITY INVOKER AS $$
DECLARE
	result victual_auth.domain_result;
	destination_row_id integer;
BEGIN
	IF victual_tracing() THEN
		PERFORM victual_trace('write_stock_transfer_destination', 'enter', jsonb_build_object('stock_row_id', p_stock_row_id, 'location_id', p_location_id));
	END IF;

	-- The caller checked the active flag. Keep the destination key until the booking commits.
	PERFORM 1 FROM public.locations WHERE id = p_location_id FOR KEY SHARE;
	IF FOUND THEN
		-- STRICT requires the source selected under the caller's product lock to still exist.
		IF p_split_amount IS NULL THEN
			UPDATE public.stock SET location_id = p_location_id, best_before_date = p_best_before_date
			WHERE id = p_stock_row_id RETURNING id INTO STRICT destination_row_id;
		ELSE
			INSERT INTO public.stock (product_id, amount, best_before_date, purchased_date, stock_id, price,
				legacy_zero_price, location_id, shopping_location_id, open, opened_date, note)
			SELECT product_id, p_split_amount, p_best_before_date, purchased_date, stock_id, price,
				legacy_zero_price, p_location_id, shopping_location_id, open, opened_date, note
			FROM public.stock WHERE id = p_stock_row_id RETURNING id INTO STRICT destination_row_id;
		END IF;
		result := (true, NULL, '{}'::jsonb, to_jsonb(destination_row_id));
	ELSE
		result := (false, 'VQ001', '{}'::jsonb, NULL);
	END IF;

	IF victual_tracing() THEN
		PERFORM victual_trace('write_stock_transfer_destination', 'exit', jsonb_build_object('stock_row_id', p_stock_row_id, 'ok', result.ok));
	END IF;
	RETURN result;
END;
$$;
