-- AddProduct writes the booking first. This operation inserts its corresponding stock row.
CREATE OR REPLACE FUNCTION insert_stock_addition(
	p_product_id integer, p_amount double precision, p_best_before_date date, p_purchased_date date,
	p_stock_id text, p_price double precision, p_location_id integer, p_shopping_location_id integer, p_note text
) RETURNS victual_auth.domain_result
LANGUAGE plpgsql VOLATILE SECURITY INVOKER AS $$
DECLARE
	destination integer := p_location_id;
	stock_row_id integer;
	result victual_auth.domain_result;
BEGIN
	IF victual_tracing() THEN
		PERFORM victual_trace('insert_stock_addition', 'enter', jsonb_build_object('product_id', p_product_id, 'location_id', p_location_id));
	END IF;

	-- Sample the product default at the stock insert, as its BEFORE trigger does.
	IF destination IS NULL THEN
		SELECT location_id INTO destination FROM public.products WHERE id = p_product_id;
	END IF;
	-- The earlier active checks have passed. The foreign key requires only existence.
	IF destination IS NOT NULL AND NOT EXISTS (SELECT 1 FROM public.locations WHERE id = destination FOR KEY SHARE) THEN
		result := (false, 'VQ001', '{}'::jsonb, NULL);
	ELSE
		INSERT INTO public.stock (product_id, amount, best_before_date, purchased_date, stock_id, price, location_id, shopping_location_id, note)
		VALUES (p_product_id, p_amount, p_best_before_date, p_purchased_date, p_stock_id, p_price, destination, p_shopping_location_id, p_note)
		RETURNING id INTO stock_row_id;
		result := (true, NULL, '{}'::jsonb, to_jsonb(stock_row_id));
	END IF;

	IF victual_tracing() THEN
		PERFORM victual_trace('insert_stock_addition', 'exit', jsonb_build_object('product_id', p_product_id, 'ok', result.ok));
	END IF;
	RETURN result;
END;
$$;
