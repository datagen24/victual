-- Before the cut-over at 0322: baseline, 0301, 0316.
-- @depends: stock_next_use
CREATE OR REPLACE VIEW products_current_price AS

/*
	Current price per product,
	based on the stock entry to use next,
	or on the last price if the product is currently not in stock
*/

-- NOTE for reviewers: the SQLite original selects `price` as a bare column alongside
-- `MAX(priority)` in the same GROUP BY product_id query, relying on the documented SQLite
-- behaviour that a bare column takes its value from the row that produced the sole MIN/MAX
-- aggregate in the query (https://www.sqlite.org/lang_select.html#bare_columns_in_an_aggregate_query).
-- PostgreSQL has no equivalent, so this is rewritten as DISTINCT ON, ordered exactly like
-- the original's ORDER BY, to pick the price from the same (highest-priority) row per
-- product_id. `priority` is unique per product_id (it's a per-partition ROW_NUMBER() in
-- stock_next_use), so the additional tie-break columns can never actually be needed, but
-- are kept for fidelity with the original ORDER BY.
SELECT
	-1 AS id, -- Dummy,
	p.id AS product_id,
	COALESCE(snu.price, plp.price) AS price
FROM products p
LEFT JOIN (
	SELECT DISTINCT ON (product_id)
		product_id,
		CASE WHEN legacy_zero_price = 1 THEN NULL ELSE price END AS price
	FROM stock_next_use
	ORDER BY product_id, priority DESC, open DESC, best_before_date ASC, purchased_date ASC
	) snu
	ON p.id = snu.product_id
LEFT JOIN cache__products_last_purchased plp
	ON p.id = plp.product_id;
