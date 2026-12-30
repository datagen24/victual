BEGIN;
\ir ../lib/scaling.sql
SELECT plan(5);

INSERT INTO mqtt_product_entities (product_id)
SELECT id FROM products WHERE active = 1 ON CONFLICT DO NOTHING;
INSERT INTO shopping_list (product_id, amount, qu_id)
SELECT p.id, i, p.qu_id_stock FROM products p CROSS JOIN generate_series(1, 8) i WHERE p.active = 1;

SELECT ok(EXISTS (SELECT FROM mqtt_state_products WHERE amount > 0)
	AND EXISTS (SELECT FROM mqtt_state_products WHERE opted_in)
	AND (SELECT count(*) FROM shopping_list) > 10, 'The ledger has stock, opted-in products and a populated list');

SELECT pg_temp.scales_linearly('mqtt_state_products',
	'SELECT * FROM mqtt_state_products WHERE amount > 0 ORDER BY product_name', size_query => 'SELECT count(*) FROM stock');
SELECT pg_temp.scales_linearly('mqtt_state_products',
	'SELECT * FROM mqtt_state_products WHERE opted_in ORDER BY product_id', size_query => 'SELECT count(*) FROM stock');
SELECT pg_temp.scales_linearly('mqtt_state_shopping_list',
	'SELECT * FROM mqtt_state_shopping_list ORDER BY position', grow => $$SELECT pg_temp.double_rows('shopping_list')$$,
	size_query => 'SELECT count(*) FROM shopping_list');
SELECT pg_temp.exceeds_bound('Negative control: compare every pair of shopping list entries',
	'SELECT count(*) FROM shopping_list a CROSS JOIN shopping_list b', grow => $$SELECT pg_temp.double_rows('shopping_list')$$,
	size_query => 'SELECT count(*) FROM shopping_list');
SELECT * FROM pg_temp.scaling_results();

SELECT * FROM finish();
ROLLBACK;
