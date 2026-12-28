-- Before the cut-over at 0322: 0292, 0302.
CREATE OR REPLACE FUNCTION rebuild_stock_log_cache_for_product(target_product_id INTEGER) RETURNS VOID SET jit = off
AS $$
BEGIN
	-- cache__products_average_price: at most one row per product_id either way (the view is
	-- GROUP BY product_id), so a DELETE followed by a conditional INSERT is exactly "make the
	-- cache agree with the view for this product", whether that means one row or none.
	DELETE FROM cache__products_average_price
	WHERE product_id = target_product_id;

	INSERT INTO cache__products_average_price
		(product_id, price)
	SELECT product_id, price
	FROM products_average_price
	WHERE product_id = target_product_id;

	-- cache__products_last_purchased: same shape, one more view.
	DELETE FROM cache__products_last_purchased
	WHERE product_id = target_product_id;

	INSERT INTO cache__products_last_purchased
		(product_id, amount, best_before_date, purchased_date, price, location_id, shopping_location_id)
	SELECT product_id, amount, best_before_date, purchased_date, price, location_id, shopping_location_id
	FROM products_last_purchased
	WHERE product_id = target_product_id;
END;
$$ LANGUAGE plpgsql;
