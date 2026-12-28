-- Before the cut-over at 0322: baseline, 0301.
-- @depends: products_resolved, products_view, stock_current
--
-- NOTE for reviewers: the SQLite original is `SELECT * FROM (three UNIONed SELECTs) x WHERE
-- x.amount_missing > 0` - a SELECT * over a single derived table, not a join, so there are no
-- colliding column names here (verified empirically: the view's columns are exactly id, name,
-- amount_missing, is_partly_in_stock). Hazard 14 does not apply to this view.
--
-- Each of the three branches groups by a product's own id (p.id or sub_p.id) while also
-- selecting other ungrouped columns of that same product row (p.min_stock_amount,
-- p.treat_opened_as_out_of_stock). Unlike the "dummy id" pattern in Hazard 10, these are
-- real, already-unique-per-id columns - not arbitrary picks - so per Hazard 6 they are added
-- to GROUP BY (safe: p.id already fixes their value, so this cannot split a group into more
-- rows). In the third branch, `p.treat_opened_as_out_of_stock` belongs to the *parent*
-- product while the GROUP BY key is the *sub* product's id; this is still safe to add because
-- the data model allows at most one parent per product (enforced by products_resolved's
-- construction), so the join can never produce more than one distinct parent per sub_p.id.
CREATE OR REPLACE VIEW stock_missing_products AS

SELECT *
FROM (

-- Products WITHOUT sub products where the amount of the sub products SHOULD NOT be cumulated
SELECT
	p.id,
	MAX(p.name) AS name,
	p.min_stock_amount - COALESCE(SUM(s.amount), 0) + (CASE WHEN p.treat_opened_as_out_of_stock = 1 THEN COALESCE(SUM(s.amount_opened), 0) ELSE 0 END) AS amount_missing,
	CASE WHEN COALESCE(SUM(s.amount), 0) > 0 THEN 1 ELSE 0 END AS is_partly_in_stock
FROM products_view p
LEFT JOIN stock_current s
	ON p.id = s.product_id
WHERE p.min_stock_amount != 0
	AND p.cumulate_min_stock_amount_of_sub_products = 0
	AND p.has_sub_products = 0
	AND p.parent_product_id IS NULL
	AND COALESCE(p.active, 0) = 1
GROUP BY p.id, p.min_stock_amount, p.treat_opened_as_out_of_stock

UNION

-- Parent products WITH sub products where the amount of the sub products SHOULD be cumulated
SELECT
	p.id,
	MAX(p.name) AS name,
	SUM(sub_p.min_stock_amount) - COALESCE(SUM(s.amount_aggregated), 0) + (CASE WHEN p.treat_opened_as_out_of_stock = 1 THEN COALESCE(SUM(s.amount_opened_aggregated), 0) ELSE 0 END) AS amount_missing,
	CASE WHEN COALESCE(SUM(s.amount), 0) > 0 THEN 1 ELSE 0 END AS is_partly_in_stock
FROM products_view p
JOIN products_resolved pr
	ON p.id = pr.parent_product_id
JOIN products sub_p
	ON pr.sub_product_id = sub_p.id
LEFT JOIN stock_current s
	ON pr.sub_product_id = s.product_id
WHERE sub_p.min_stock_amount != 0
	AND p.cumulate_min_stock_amount_of_sub_products = 1
	AND COALESCE(p.active, 0) = 1
GROUP BY p.id, p.treat_opened_as_out_of_stock

UNION

-- Sub products where the amount SHOULD NOT be cumulated into the parent product
SELECT
	sub_p.id,
	MAX(sub_p.name) AS name,
	SUM(sub_p.min_stock_amount) - COALESCE(SUM(s.amount_aggregated), 0) + (CASE WHEN p.treat_opened_as_out_of_stock = 1 THEN COALESCE(SUM(s.amount_opened_aggregated), 0) ELSE 0 END) AS amount_missing,
	CASE WHEN COALESCE(SUM(s.amount), 0) > 0 THEN 1 ELSE 0 END AS is_partly_in_stock
FROM products p
JOIN products_resolved pr
	ON p.id = pr.parent_product_id
JOIN products sub_p
	ON pr.sub_product_id = sub_p.id
LEFT JOIN stock_current s
	ON pr.sub_product_id = s.product_id
WHERE sub_p.min_stock_amount != 0
	AND p.cumulate_min_stock_amount_of_sub_products = 0
	AND COALESCE(p.active, 0) = 1
GROUP BY sub_p.id, p.treat_opened_as_out_of_stock
) x
WHERE x.amount_missing > 0;
