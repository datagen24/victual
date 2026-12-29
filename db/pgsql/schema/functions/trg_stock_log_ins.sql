-- Before the cut-over at 0322: baseline, 0302.
CREATE OR REPLACE FUNCTION trg_stock_log_INS() RETURNS TRIGGER SET jit = off
AS $$
BEGIN
	IF victual_tracing() THEN
		PERFORM victual_trace(TG_NAME, 'enter', jsonb_build_object('op', TG_OP, 'table', TG_TABLE_NAME, 'id', NEW.id));
	END IF;

	-- Update products_average_price cache
	INSERT INTO cache__products_average_price
		(product_id, price)
	SELECT product_id, price
	FROM products_average_price
	WHERE product_id = NEW.product_id
	ON CONFLICT (product_id) DO UPDATE SET
		price = EXCLUDED.price;

	-- Update products_last_purchased cache
	INSERT INTO cache__products_last_purchased
		(product_id, amount, best_before_date, purchased_date, price, location_id, shopping_location_id)
	SELECT product_id, amount, best_before_date, purchased_date, price, location_id, shopping_location_id
	FROM products_last_purchased
	WHERE product_id = NEW.product_id
	ON CONFLICT (product_id) DO UPDATE SET
		amount = EXCLUDED.amount,
		best_before_date = EXCLUDED.best_before_date,
		purchased_date = EXCLUDED.purchased_date,
		price = EXCLUDED.price,
		location_id = EXCLUDED.location_id,
		shopping_location_id = EXCLUDED.shopping_location_id;

	RETURN NULL;
END;
$$ LANGUAGE plpgsql;
