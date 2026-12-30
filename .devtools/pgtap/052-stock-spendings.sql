-- Issue #1165. Report totals over price history. The HTTP permission checks are covered
-- by StockCoverageTest and price-visibility-tests.php.
BEGIN;

SELECT plan(7);

INSERT INTO locations (id, name) VALUES (95200, 'Spending report pantry');
INSERT INTO quantity_units (id, name) VALUES (95200, 'Spending report unit');
INSERT INTO users (id, username, password) VALUES (95200, 'spending-report-caller', 'fixture');
INSERT INTO product_groups (id, name) VALUES (95200, 'Spending report dry goods');
INSERT INTO shopping_locations (id, name) VALUES (95201, 'Spending report grocer'), (95202, 'Spending report market');

INSERT INTO products (id, name, product_group_id, location_id, qu_id_purchase, qu_id_stock, qu_id_consume, qu_id_price)
VALUES (95201, 'Spending report almonds', 95200, 95200, 95200, 95200, 95200, 95200),
	(95202, 'Spending report beans', 95200, 95200, 95200, 95200, 95200, 95200),
	(95203, 'Spending report celery', NULL, 95200, 95200, 95200, 95200, 95200);

INSERT INTO stock_log (product_id, amount, price, purchased_date, stock_id, transaction_type, user_id, location_id, shopping_location_id)
VALUES (95201, 1, 11, '2026-04-30', 'spendings-before', 'purchase', 95200, 95200, 95201),
	(95201, 4, 2.50, '2026-05-01', 'spendings-start', 'purchase', 95200, 95200, 95201),
	(95202, 2, 1.50, '2026-05-15', 'spendings-beans', 'purchase', 95200, 95200, 95202),
	(95203, 1, 7, '2026-05-15', 'spendings-celery', 'purchase', 95200, 95200, NULL),
	(95201, 3, 9, '2026-05-20', 'spendings-self-made', 'self-production', 95200, 95200, 95201),
	(95201, 0.75, 0.125, '2026-05-31', 'spendings-end', 'purchase', 95200, 95200, 95202),
	(95201, 1, 13, '2026-06-01', 'spendings-after', 'purchase', 95200, 95200, 95202);

SELECT results_eq(
	$$SELECT * FROM stock_spendings('2026-05-01', '2026-05-31', 'product', false, NULL) ORDER BY name COLLATE nocase$$,
	$$VALUES (95201, 'Spending report almonds', 95200, 'Spending report dry goods', 10.09375::DOUBLE PRECISION),
		(95202, 'Spending report beans', 95200, 'Spending report dry goods', 3::DOUBLE PRECISION),
		(95203, 'Spending report celery', NULL, NULL, 7::DOUBLE PRECISION)$$,
	'Product totals include both date bounds, exclude adjacent dates and self-production, and retain group details'
);

SELECT results_eq(
	$$SELECT id, name, total FROM stock_spendings('2026-05-01', '2026-05-31', 'productgroup', true, NULL) ORDER BY name COLLATE nocase$$,
	$$VALUES (95200, 'Spending report dry goods', 13.09375::DOUBLE PRECISION),
		(NULL, NULL, 7::DOUBLE PRECISION)$$,
	'Group totals sum all products in each group and include an unassigned group'
);

SELECT results_eq(
	$$SELECT id, name, total FROM stock_spendings('2026-05-01', '2026-05-31', 'store', true, 95200) ORDER BY name COLLATE nocase$$,
	$$VALUES (95201, 'Spending report grocer', 10::DOUBLE PRECISION),
		(95202, 'Spending report market', 3.09375::DOUBLE PRECISION),
		(NULL, NULL, 7::DOUBLE PRECISION)$$,
	'Store totals follow the purchase store and include an unassigned store'
);

SELECT results_eq(
	$$SELECT id FROM stock_spendings('2026-05-01', '2026-05-31', 'product', true, 95200) ORDER BY id$$,
	$$VALUES (95201), (95202)$$,
	'A group filter selects its products'
);

SELECT results_eq(
	$$SELECT id FROM stock_spendings('2026-05-01', '2026-05-31', 'product', true, NULL)$$,
	$$VALUES (95203)$$,
	'An ungrouped filter selects products without a group'
);

SELECT results_eq(
	$$SELECT total FROM stock_spendings('2026-05-31', NULL, 'product', false, NULL) WHERE id = 95201$$,
	$$VALUES (13.09375::DOUBLE PRECISION)$$,
	'An open-ended range includes purchases from the start day onwards'
);

SELECT is_empty(
	$$SELECT * FROM stock_spendings('2026-05-31', '2026-05-01', 'product', false, NULL)$$,
	'A reversed range yields no rows'
);

SELECT * FROM finish();
ROLLBACK;
