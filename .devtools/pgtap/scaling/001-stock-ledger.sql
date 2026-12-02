-- Scaling bounds for the hot objects that read the stock ledger (issue #1159).
--
-- Runs against victual_pgtap_ledger, which run-tests.sh migrates and fills with
-- .devtools/pgsql/ledger-generator.php before this directory runs, so the ledger has the
-- shapes StockService writes: purchases at varying prices, FIFO consumes, partial opens
-- that split an entry, edits, undone bookings and transfers. Each assertion measures one
-- statement a hot path runs, doubles the ledger with pg_temp.double_stock_ledger(), and
-- measures again; see ../lib/scaling.sql for the measures and the bound.
--
-- The statements are the ones the paths run: the whole view where a page or a client reads
-- all of it, one product where the path names one. "The product" is the one with the most
-- stock_log rows, so a per-product cost that follows that product's own history is
-- measured where it is largest.
--
-- Two of the generated products are made substitutes of it below, so
-- product_substitutions_resolved has rows to return. That runs inside this file's
-- transaction and is rolled back with it.

BEGIN;

\ir ../lib/scaling.sql

SELECT plan(19);

CREATE TEMP TABLE scaling_product AS
SELECT product_id AS id
FROM stock_log
GROUP BY product_id
ORDER BY COUNT(*) DESC, product_id
LIMIT 1;

CREATE TEMP TABLE scaling_booking AS
SELECT MAX(id) AS id FROM stock_log WHERE product_id = (SELECT id FROM scaling_product) AND undone = 0;

UPDATE products SET parent_product_id = (SELECT id FROM scaling_product)
WHERE id IN (
	SELECT p.id FROM products p
	WHERE p.id <> (SELECT id FROM scaling_product) AND p.parent_product_id IS NULL
		AND EXISTS (SELECT 1 FROM stock s WHERE s.product_id = p.id)
		AND NOT EXISTS (SELECT 1 FROM products c WHERE c.parent_product_id = p.id)
	ORDER BY p.id
	LIMIT 2
);

SELECT ok(
	(SELECT COUNT(*) FROM stock_log) >= 2000
		AND (SELECT COUNT(*) FROM stock_entry_origins) > 0
		AND (SELECT COUNT(*) FROM stock_log WHERE transaction_type = 'stock-edit-new') > 0
		AND (SELECT COUNT(*) FROM stock_log WHERE undone = 1) > 0,
	'The generated ledger holds at least 2,000 stock_log rows, with splits, edits and undone bookings'
);

-- Stock overview, GET /api/stock and the MCP stock reads.
SELECT pg_temp.scales_linearly('stock_current', 'SELECT * FROM stock_current');
SELECT pg_temp.scales_linearly('stock_missing_products', 'SELECT * FROM stock_missing_products');
SELECT pg_temp.scales_linearly('uihelper_stock_current_overview', 'SELECT * FROM uihelper_stock_current_overview');

-- Product details (StockService::GetProductDetails()).
SELECT pg_temp.scales_linearly('uihelper_product_details',
	format('SELECT * FROM uihelper_product_details WHERE id = %s', (SELECT id FROM scaling_product)));
SELECT pg_temp.scales_linearly('product_substitutions_resolved',
	format('SELECT * FROM product_substitutions_resolved WHERE to_product_id = %s', (SELECT id FROM scaling_product)));
SELECT pg_temp.scales_linearly('products_current_price',
	format('SELECT * FROM products_current_price WHERE product_id = %s', (SELECT id FROM scaling_product)));
SELECT pg_temp.scales_linearly('stock_average_product_shelf_life',
	format('SELECT * FROM stock_average_product_shelf_life WHERE id = %s', (SELECT id FROM scaling_product)));
SELECT pg_temp.scales_linearly('stock_current_locations',
	format('SELECT * FROM stock_current_locations WHERE product_id = %s', (SELECT id FROM scaling_product)));

-- Consume and the product's stock entries (stock_next_use is the default consume order).
SELECT pg_temp.scales_linearly('stock_next_use',
	format('SELECT * FROM stock_next_use WHERE product_id = %s', (SELECT id FROM scaling_product)));

-- The price caches every stock_log write refreshes, and what they read.
SELECT pg_temp.scales_linearly('products_average_price',
	format('SELECT * FROM products_average_price WHERE product_id = %s', (SELECT id FROM scaling_product)));
SELECT pg_temp.scales_linearly('products_last_purchased',
	format('SELECT * FROM products_last_purchased WHERE product_id = %s', (SELECT id FROM scaling_product)));
SELECT pg_temp.scales_linearly('products_price_history',
	format('SELECT * FROM products_price_history WHERE product_id = %s', (SELECT id FROM scaling_product)));
SELECT pg_temp.scales_linearly('stock_edited_entries', 'SELECT * FROM stock_edited_entries');

-- The stock_log triggers, measured by tuples read because a plan does not show what a
-- trigger runs. A booking, an undo, a deleted booking, and the rebuild the last two call.
SELECT pg_temp.scales_linearly('trg_stock_log_ins',
	format($$INSERT INTO stock_log (product_id, amount, stock_id, transaction_type, price, purchased_date, best_before_date, user_id)
		VALUES (%s, 1, 'scaling-probe', 'purchase', 2.5, DATE '2026-01-01', DATE '2026-06-01', 1)$$, (SELECT id FROM scaling_product)),
	measure => 'reads');
SELECT pg_temp.scales_linearly('trg_stock_log_upd',
	format('UPDATE stock_log SET undone = 1, undone_timestamp = CURRENT_TIMESTAMP WHERE id = %s', (SELECT id FROM scaling_booking)),
	measure => 'reads');
SELECT pg_temp.scales_linearly('trg_stock_log_del',
	format('DELETE FROM stock_log WHERE id = %s', (SELECT id FROM scaling_booking)),
	measure => 'reads');
SELECT pg_temp.scales_linearly('rebuild_stock_log_cache_for_product',
	format('SELECT rebuild_stock_log_cache_for_product(%s)', (SELECT id FROM scaling_product)),
	measure => 'reads');

-- Negative control: a join of each product's bookings with each other is quadratic in that
-- product's history. Doubling the ledger doubles every product's history, so the same
-- measure must report an exponent above the bound, or the bound proves nothing about this
-- ledger.
SELECT pg_temp.exceeds_bound(
	'Negative control: a per-product self-join of stock_log',
	'SELECT COUNT(*) FROM stock_log a JOIN stock_log b ON b.product_id = a.product_id'
);

SELECT * FROM pg_temp.scaling_results();

SELECT * FROM finish();

ROLLBACK;
