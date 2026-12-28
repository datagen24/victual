-- Before the cut-over at 0322: baseline, 0276, 0301, 0316.
-- @depends: product_barcodes_comma_separated, products_view, stock_current, stock_missing_products
CREATE OR REPLACE VIEW uihelper_stock_current_overview AS
SELECT
	p.id,
	sc.amount_opened AS amount_opened,
	p.tare_weight AS tare_weight,
	p.enable_tare_weight_handling AS enable_tare_weight_handling,
	sc.amount AS amount,
	sc.value as value,
	sc.product_id AS product_id,
	COALESCE(sc.best_before_date, '2888-12-31') AS best_before_date,
	CASE WHEN EXISTS(SELECT id FROM stock_missing_products WHERE id = sc.product_id) THEN 1 ELSE 0 END AS product_missing,
	p.name AS product_name,
	pg.name AS product_group_name,
	sl.name AS default_store_name,
	CASE WHEN EXISTS(SELECT * FROM shopping_list WHERE shopping_list.product_id = sc.product_id) THEN 1 ELSE 0 END AS on_shopping_list,
	qu_stock.name AS qu_stock_name,
	qu_stock.name_plural AS qu_stock_name_plural,
	qu_purchase.name AS qu_purchase_name,
	qu_purchase.name_plural AS qu_purchase_name_plural,
	qu_consume.name AS qu_consume_name,
	qu_consume.name_plural AS qu_consume_name_plural,
	qu_price.name AS qu_price_name,
	qu_price.name_plural AS qu_price_name_plural,
	sc.is_aggregated_amount,
	sc.amount_opened_aggregated,
	sc.amount_aggregated,
	p.calories AS product_calories,
	sc.amount * p.calories AS calories,
	sc.amount_aggregated * p.calories AS calories_aggregated,
	p.quick_consume_amount,
	p.quick_consume_amount / p.qu_factor_consume_to_stock AS quick_consume_amount_qu_consume,
	p.quick_open_amount,
	p.quick_open_amount / p.qu_factor_consume_to_stock AS quick_open_amount_qu_consume,
	p.due_type,
	plp.purchased_date AS last_purchased,
	plp.price AS last_price,
	pap.price as average_price,
	p.min_stock_amount,
	pbcs.barcodes AS product_barcodes,
	p.description AS product_description,
	l.name AS product_default_location_name,
	p_parent.id AS parent_product_id,
	p_parent.name AS parent_product_name,
	p.picture_file_name AS product_picture_file_name,
	p.no_own_stock AS product_no_own_stock,
	p.qu_factor_purchase_to_stock AS product_qu_factor_purchase_to_stock,
	p.qu_factor_price_to_stock AS product_qu_factor_price_to_stock,
	sc.is_in_stock_or_below_min_stock,
	p.disable_open,
	p3.quick_refill_amount,
	p3.default_refill_location_id_from,
	p3.default_refill_location_id_to,
	sc.value_incomplete
FROM (
	-- Plan 28's migration 0275 (below this one in the merged tree) widened stock_current by
	-- one column, appending amount_measured after due_type. The `SELECT *` branch below picks
	-- that up automatically, but the two branches that stand in for a product with no stock
	-- row spell every column out as a literal and did not, before this fix - a UNION whose
	-- branches disagree on column count, found here while merging plan 28's landed PR into
	-- this branch (`each UNION query must have the same number of columns`, PostgreSQL
	-- 16.13). The extra `0` restores the count; a product with no stock has nothing measured
	-- either.
	SELECT *, 1 AS is_in_stock_or_below_min_stock
	FROM stock_current
	WHERE best_before_date IS NOT NULL
	UNION
	SELECT m.id, 0, 0, 0, NULL::date, 0, 0, 0, p.due_type, 0, 0, 1 AS is_in_stock_or_below_min_stock
	FROM stock_missing_products m
	JOIN products p
		ON m.id = p.id
	WHERE m.id NOT IN (SELECT product_id FROM stock_current)
	UNION
	SELECT p2.id, 0, 0, 0, NULL::date, 0, 0, 0, p2.due_type, 0, 0, 0 AS is_in_stock_or_below_min_stock
	FROM products p2
	WHERE active = 1
		AND p2.id NOT IN (SELECT product_id FROM stock_current UNION SELECT id FROM stock_missing_products)
	) sc
JOIN products_view p
	ON sc.product_id = p.id
JOIN locations l
	ON p.location_id = l.id
JOIN quantity_units qu_stock
	ON p.qu_id_stock = qu_stock.id
JOIN quantity_units qu_purchase
	ON p.qu_id_purchase = qu_purchase.id
JOIN quantity_units qu_consume
	ON p.qu_id_consume = qu_consume.id
JOIN quantity_units qu_price
	ON p.qu_id_price = qu_price.id
LEFT JOIN product_groups pg
	ON p.product_group_id = pg.id
LEFT JOIN shopping_locations sl
	ON p.shopping_location_id = sl.id
LEFT JOIN cache__products_last_purchased plp
	ON sc.product_id = plp.product_id
LEFT JOIN cache__products_average_price pap
	ON sc.product_id = pap.product_id
LEFT JOIN product_barcodes_comma_separated pbcs
	ON sc.product_id = pbcs.product_id
LEFT JOIN products p_parent
	ON p.parent_product_id = p_parent.id
-- Plain, not products_view: only the three new columns are wanted here, and products_view's
-- own `p.*` cannot supply them yet (see the comment above this view).
JOIN products p3
	ON p3.id = p.id
WHERE p.hide_on_stock_overview = 0;
