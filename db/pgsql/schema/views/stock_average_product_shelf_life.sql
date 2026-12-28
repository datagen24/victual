-- Before the cut-over at 0322: baseline, 0301.
-- @depends: stock_edited_entries
--
-- NOTE for reviewers: JULIANDAY(a) - JULIANDAY(b) is translated per the porting rules as
-- EXTRACT(EPOCH FROM (a::timestamp - b::timestamp)) / 86400.0. EXTRACT() itself returns
-- NUMERIC in PostgreSQL (not double precision), and dividing by the numeric literal 86400.0
-- keeps it NUMERIC, so the whole expression is cast to double precision explicitly -
-- otherwise AVG() below would return NUMERIC too, which serialises as a JSON string instead
-- of a number. Also, `CASE WHEN x.product_id IS NULL ...` is rewritten as
-- `CASE WHEN COUNT(x.product_id) = 0 ...`: x.product_id is not the GROUP BY key (p.id is,
-- though the two are always equal via the LEFT JOIN condition) and PostgreSQL's GROUP BY
-- validation does not infer that equality from a join predicate, so the bare reference is
-- replaced with the equivalent aggregate (COUNT ignores the NULLs a non-matching LEFT JOIN
-- produces, so it is 0 exactly when the original bare column would have been NULL).
CREATE OR REPLACE VIEW stock_average_product_shelf_life AS
SELECT
	p.id,
	CASE WHEN COUNT(x.product_id) = 0 THEN -1 ELSE AVG(x.shelf_life_days) END AS average_shelf_life_days
FROM products p
LEFT JOIN (
		SELECT
			sl_p.product_id,
			(EXTRACT(EPOCH FROM (sl_p.best_before_date::timestamp - sl_p.purchased_date::timestamp)) / 86400.0)::double precision AS shelf_life_days
		FROM stock_log sl_p
		WHERE sl_p.undone = 0
			AND (
				(sl_p.transaction_type IN ('purchase', 'inventory-correction', 'self-production') AND sl_p.stock_id NOT IN (SELECT stock_id FROM stock_edited_entries))
				OR (sl_p.transaction_type = 'stock-edit-new' AND sl_p.stock_id IN (SELECT stock_id FROM stock_edited_entries))
			)
	) x
	ON p.id = x.product_id
GROUP BY p.id;
