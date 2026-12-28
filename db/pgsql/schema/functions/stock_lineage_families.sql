-- Before the cut-over at 0322: 0304.
--
-- Families: a tag plus the tags stock_entry_origins links to it, per product. Only families
-- without any lineage data are returned, so the backfill never mixes `derived` rows into what a
-- lineage-aware writer recorded.
CREATE OR REPLACE FUNCTION stock_lineage_families(p_product INTEGER DEFAULT NULL)
RETURNS TABLE (product_id INTEGER, stock_id TEXT, root TEXT, class TEXT)
LANGUAGE sql STABLE AS $$
	WITH ids AS (
		SELECT s.product_id, s.stock_id FROM stock s WHERE p_product IS NULL OR s.product_id = p_product
		UNION
		SELECT l.product_id, l.stock_id FROM stock_log l
		WHERE (p_product IS NULL OR l.product_id = p_product) AND l.stock_id IS NOT NULL
	), fam AS (
		SELECT i.product_id, i.stock_id, COALESCE(o.origin_stock_id, i.stock_id) AS root
		FROM ids i LEFT JOIN stock_entry_origins o ON o.stock_id = i.stock_id
	), tracked AS (
		SELECT DISTINCT f.product_id, f.root
		FROM fam f
		WHERE EXISTS (SELECT 1 FROM stock s JOIN stock_row_lots rl ON rl.stock_row_id = s.id
				WHERE s.product_id = f.product_id AND s.stock_id = f.stock_id)
			OR EXISTS (SELECT 1 FROM stock_log l JOIN stock_booking_lots bl ON bl.booking_id = l.id
				WHERE l.product_id = f.product_id AND l.stock_id = f.stock_id)
	), live AS (
		SELECT f.product_id, f.root, l.amount, stock_log_is_addition(l.transaction_type, l.amount) AS is_add,
			stock_log_lineage_delta(l.transaction_type, l.amount) AS delta
		FROM stock_log l JOIN fam f ON f.stock_id = l.stock_id AND f.product_id = l.product_id
		WHERE l.undone = 0
	), b AS (
		SELECT live.product_id, live.root,
			count(*) FILTER (WHERE is_add) AS n_add,
			COALESCE(sum(amount) FILTER (WHERE is_add), 0) AS sum_add,
			count(*) FILTER (WHERE NOT is_add) AS n_other,
			COALESCE(sum(delta), 0) AS delta_sum
		FROM live GROUP BY live.product_id, live.root
	), r AS (
		SELECT f.product_id, f.root, count(s.id) AS n_rows, COALESCE(sum(s.amount), 0) AS rows_sum
		FROM fam f LEFT JOIN stock s ON s.stock_id = f.stock_id AND s.product_id = f.product_id
		GROUP BY f.product_id, f.root
	), stat AS (
		SELECT r.product_id, r.root,
			CASE
				WHEN COALESCE(b.n_add, 0) = 0 AND r.n_rows = 0 THEN 'N'
				WHEN COALESCE(b.n_add, 0) = 1 AND stock_amounts_equal(COALESCE(b.delta_sum, 0), r.rows_sum) THEN 'E'
				WHEN COALESCE(b.n_add, 0) >= 2 AND COALESCE(b.n_other, 0) = 0 AND r.n_rows = 1
					AND stock_amounts_equal(b.sum_add, r.rows_sum) THEN 'X'
				ELSE 'U' END AS class
		FROM r LEFT JOIN b ON b.product_id = r.product_id AND b.root = r.root
	)
	SELECT f.product_id, f.stock_id, f.root, st.class
	FROM fam f
	JOIN stat st ON st.product_id = f.product_id AND st.root = f.root
	WHERE NOT EXISTS (SELECT 1 FROM tracked t WHERE t.product_id = f.product_id AND t.root = f.root)
$$;
