-- Before the cut-over at 0322: baseline, 0301.
--
-- NOTE for reviewers: cache__quantity_unit_conversions_resolved.factor is declared TEXT
-- (see db/pgsql/baseline/01_tables.sql / migrations/0225.sql - this matches the upstream
-- SQLite schema, which also declares it TEXT). It is populated exclusively from the
-- computed `factor` column of quantity_unit_conversions_resolved below, which is a real
-- number, so an explicit cast back to double precision is required here to avoid leaking
-- a TEXT-typed (and, if IFNULL/COALESCE's other branch were left as a bare numeric
-- literal, possibly NUMERIC-typed) value into qu_factor_*_to_stock.
CREATE OR REPLACE VIEW products_view AS
SELECT
	p.id,
	p.name,
	p.description,
	p.product_group_id,
	p.active,
	p.location_id,
	p.shopping_location_id,
	p.qu_id_purchase,
	p.qu_id_stock,
	p.min_stock_amount,
	p.default_best_before_days,
	p.default_best_before_days_after_open,
	p.default_best_before_days_after_freezing,
	p.default_best_before_days_after_thawing,
	p.picture_file_name,
	p.enable_tare_weight_handling,
	p.tare_weight,
	p.not_check_stock_fulfillment_for_recipes,
	p.parent_product_id,
	p.calories,
	p.cumulate_min_stock_amount_of_sub_products,
	p.due_type,
	p.quick_consume_amount,
	p.hide_on_stock_overview,
	p.default_stock_label_type,
	p.should_not_be_frozen,
	p.treat_opened_as_out_of_stock,
	p.no_own_stock,
	p.default_consume_location_id,
	p.move_on_open,
	p.row_created_timestamp,
	p.qu_id_consume,
	p.auto_reprint_stock_label,
	p.quick_open_amount,
	p.qu_id_price,
	p.disable_open,
	p.default_purchase_price_type,
	-- EXISTS rather than a scalar subquery: a product with more than one sub-product makes
	-- the original return several rows, which SQLite quietly reduces to the first one and
	-- PostgreSQL rejects as a cardinality violation
	CASE WHEN EXISTS(SELECT 1 FROM products WHERE parent_product_id = p.id) THEN 1 ELSE 0 END AS has_sub_products,
	COALESCE(quc_purchase.factor::double precision, 1.0::double precision) AS qu_factor_purchase_to_stock,
	COALESCE(quc_consume.factor::double precision, 1.0::double precision) AS qu_factor_consume_to_stock,
	COALESCE(quc_price.factor::double precision, 1.0::double precision) AS qu_factor_price_to_stock
FROM products p
LEFT JOIN cache__quantity_unit_conversions_resolved quc_purchase
	ON p.id = quc_purchase.product_id
	AND p.qu_id_purchase = quc_purchase.from_qu_id
	AND p.qu_id_stock = quc_purchase.to_qu_id
LEFT JOIN cache__quantity_unit_conversions_resolved quc_consume
	ON p.id = quc_consume.product_id
	AND p.qu_id_consume = quc_consume.from_qu_id
	AND p.qu_id_stock = quc_consume.to_qu_id
LEFT JOIN cache__quantity_unit_conversions_resolved quc_price
	ON p.id = quc_price.product_id
	AND p.qu_id_price = quc_price.from_qu_id
	AND p.qu_id_stock = quc_price.to_qu_id;
