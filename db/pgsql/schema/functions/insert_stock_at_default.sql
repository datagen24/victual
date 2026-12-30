CREATE OR REPLACE FUNCTION insert_stock_at_default(
	p_product_id integer, p_amount double precision, p_best_before_date date, p_purchased_date date,
	p_stock_id text, p_price double precision, p_legacy_zero_price integer, p_shopping_location_id integer,
	p_note text, p_open integer, p_opened_date date, p_opened_amount double precision,
	p_opened_qu_id integer, p_opened_tare double precision, p_opened_measured_at timestamptz
) RETURNS victual_auth.domain_result
LANGUAGE plpgsql VOLATILE SECURITY INVOKER AS $$
DECLARE
	destination integer;
	stock_row_id integer;
	result victual_auth.domain_result;
BEGIN
	IF victual_tracing() THEN
		PERFORM victual_trace('insert_stock_at_default', 'enter', jsonb_build_object('product_id', p_product_id));
	END IF;

	-- PostgreSQL checks amount and measurement coherence before the location FK.
	-- Let the INSERT report an invalid historical snapshot in that same order.
	IF p_amount >= 0 AND (
		(p_opened_amount IS NULL AND p_opened_qu_id IS NULL)
		OR (p_opened_amount IS NOT NULL AND p_opened_qu_id IS NOT NULL AND p_open = 1 AND p_amount = 1)
	) THEN
		SELECT location_id INTO destination FROM public.products WHERE id = p_product_id;
	END IF;

	IF destination IS NOT NULL AND NOT EXISTS (SELECT 1 FROM public.locations WHERE id = destination FOR KEY SHARE) THEN
		result := (false, 'VQ001', '{}'::jsonb, NULL);
	ELSE
		INSERT INTO public.stock (product_id, amount, best_before_date, purchased_date, stock_id, price,
			legacy_zero_price, location_id, shopping_location_id, note, open, opened_date,
			opened_amount, opened_qu_id, opened_tare, opened_measured_at)
		VALUES (p_product_id, p_amount, p_best_before_date, p_purchased_date, p_stock_id, p_price,
			p_legacy_zero_price, destination, p_shopping_location_id, p_note, p_open, p_opened_date,
			p_opened_amount, p_opened_qu_id, p_opened_tare, p_opened_measured_at)
		RETURNING id INTO stock_row_id;
		result := (true, NULL, '{}'::jsonb, to_jsonb(stock_row_id));
	END IF;

	IF victual_tracing() THEN
		PERFORM victual_trace('insert_stock_at_default', 'exit', jsonb_build_object('product_id', p_product_id, 'ok', result.ok));
	END IF;
	RETURN result;
END;
$$;
