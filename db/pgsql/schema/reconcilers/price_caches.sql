-- The two price caches hold what these views answer. They are deleted and refilled rather than
-- upserted, because a view that no longer returns a product must also lose that product's row.
-- @depends: products_average_price, products_last_purchased
DELETE FROM cache__products_average_price;

INSERT INTO cache__products_average_price
	(product_id, price)
SELECT product_id, price
FROM products_average_price;

DELETE FROM cache__products_last_purchased;

INSERT INTO cache__products_last_purchased
	(product_id, amount, best_before_date, purchased_date, price, location_id, shopping_location_id)
SELECT product_id, amount, best_before_date, purchased_date, price, location_id, shopping_location_id
FROM products_last_purchased;
