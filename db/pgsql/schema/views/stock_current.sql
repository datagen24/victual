-- Before the cut-over at 0322: baseline, 0275, 0289, 0298, 0301, 0316.
-- @depends: products_resolved
CREATE OR REPLACE VIEW stock_current AS
SELECT
	pr.parent_product_id AS product_id,
	COALESCE((SELECT SUM(amount) FROM stock WHERE product_id = pr.parent_product_id), 0) AS amount,
	SUM(s.amount * COALESCE(qucr.factor::double precision, CASE WHEN pr.parent_product_id = pr.sub_product_id THEN 1.0::double precision ELSE 0.0::double precision END)) AS amount_aggregated,
	COALESCE(CAST(ROUND(CAST((SELECT SUM(COALESCE(price,0) * amount) FROM stock WHERE product_id = pr.parent_product_id) AS numeric), 2) AS double precision), 0) AS value,
	MIN(s.best_before_date) AS best_before_date,
	COALESCE((SELECT SUM(amount) FROM stock WHERE product_id = pr.parent_product_id AND open = 1), 0) AS amount_opened,
	-- Fix for issue #622: an unconvertible sub product (or one whose only resolved
	-- conversion has a non-positive factor) contributes 0, not its raw amount, to the
	-- opened aggregate - same rule as amount_aggregated above, per D4 (issue #553).
	COALESCE(SUM(CASE WHEN s.open = 1 THEN s.amount * COALESCE(qucr.factor::double precision, CASE WHEN pr.parent_product_id = pr.sub_product_id THEN 1.0::double precision ELSE 0.0::double precision END) ELSE 0 END), 0) AS amount_opened_aggregated,
	CASE WHEN COUNT(p_sub.parent_product_id) > 0  THEN 1 ELSE 0 END AS is_aggregated_amount,
	MAX(p_parent.due_type) AS due_type,
	COALESCE(SUM(s.opened_amount * qucr_measure.factor::double precision * COALESCE(qucr.factor::double precision, CASE WHEN pr.parent_product_id = pr.sub_product_id THEN 1.0::double precision ELSE 0.0::double precision END)), 0) AS amount_measured,
	-- The parent's own stock only, like value (open question 1)
	CASE WHEN EXISTS (SELECT 1 FROM stock WHERE product_id = pr.parent_product_id AND (price IS NULL OR legacy_zero_price = 1)) THEN 1 ELSE 0 END AS value_incomplete
FROM products_resolved pr
JOIN stock s
	ON pr.sub_product_id = s.product_id
JOIN products p_parent
	ON pr.parent_product_id = p_parent.id
	AND p_parent.active = 1
JOIN products p_sub
	ON pr.sub_product_id = p_sub.id
	AND p_sub.active = 1
LEFT JOIN cache__quantity_unit_conversions_resolved qucr
	ON pr.sub_product_id = qucr.product_id
	AND p_sub.qu_id_stock = qucr.from_qu_id
	AND p_parent.qu_id_stock = qucr.to_qu_id
	-- Fix for issue #622: a resolved but non-positive factor must exclude the sub product
	-- exactly like no resolved conversion at all (D4, issue #553), not be divided/multiplied
	-- into the aggregate. qucr.factor is TEXT, so CAST(... AS NUMERIC) is needed to compare
	-- it at all - same cast StockService::SubstitutionAwareProductIdWhereClause() uses.
	AND CAST(qucr.factor AS NUMERIC) > 0
LEFT JOIN cache__quantity_unit_conversions_resolved qucr_measure
	ON s.product_id = qucr_measure.product_id
	AND s.opened_qu_id = qucr_measure.from_qu_id
	AND p_sub.qu_id_stock = qucr_measure.to_qu_id
GROUP BY pr.parent_product_id
HAVING SUM(s.amount) > 0

UNION

-- This is the same as above but sub products not rolled up (no QU conversion and column is_aggregated_amount = 0 here)
SELECT
	pr.sub_product_id AS product_id,
	SUM(s.amount) AS amount,
	SUM(s.amount) AS amount_aggregated,
	CAST(ROUND(CAST(SUM(COALESCE(s.price, 0) * s.amount) AS numeric), 2) AS double precision) AS value,
	MIN(s.best_before_date) AS best_before_date,
	COALESCE((SELECT SUM(amount) FROM stock WHERE product_id = pr.sub_product_id AND open = 1), 0) AS amount_opened,
	COALESCE((SELECT SUM(amount) FROM stock WHERE product_id = pr.sub_product_id AND open = 1), 0) AS amount_opened_aggregated,
	0 AS is_aggregated_amount,
	MAX(p_sub.due_type) AS due_type,
	COALESCE(SUM(s.opened_amount * qucr_measure.factor::double precision), 0) AS amount_measured,
	MAX(CASE WHEN s.price IS NULL OR s.legacy_zero_price = 1 THEN 1 ELSE 0 END) AS value_incomplete
FROM products_resolved pr
JOIN stock s
	ON pr.sub_product_id = s.product_id
JOIN products p_sub
	ON pr.sub_product_id = p_sub.id
	AND p_sub.active = 1
LEFT JOIN cache__quantity_unit_conversions_resolved qucr_measure
	ON s.product_id = qucr_measure.product_id
	AND s.opened_qu_id = qucr_measure.from_qu_id
	AND p_sub.qu_id_stock = qucr_measure.to_qu_id
WHERE pr.parent_product_id != pr.sub_product_id
GROUP BY pr.sub_product_id
HAVING SUM(s.amount) > 0;
