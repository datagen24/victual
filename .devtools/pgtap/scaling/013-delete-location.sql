BEGIN;
\ir ../lib/scaling.sql

SELECT plan(7);

-- Include an absent stock key. A sequential scan could otherwise satisfy the first match cheaply.
INSERT INTO locations (id, name) VALUES (98601, 'Scaling delete target');
SELECT is((SELECT count(*) FROM stock WHERE location_id = 98601), 0::bigint, 'no stock references the probe location');

-- For a frequent location, EXISTS can use a sequential scan and stop at the first match.
-- Ledger growth can change where that match falls in the heap. Give the planner a rare key.
INSERT INTO locations (id, name) VALUES (98602, 'Scaling stocked delete target');
INSERT INTO stock (product_id, amount, stock_id, location_id)
VALUES ((SELECT min(product_id) FROM stock), 1, 'scaling-delete-stock', 98602);
SELECT is((SELECT count(*) FROM stock WHERE location_id = 98602), 1::bigint, 'one stock row references the stocked probe location');
ANALYZE stock;

SELECT pg_temp.scales_linearly('delete_location',
	'SELECT public.delete_location(98601, true)',
	grow => 'SELECT pg_temp.double_stock_ledger()', measure => 'reads',
	size_query => 'SELECT count(*) FROM stock', max_exponent => 0.5);
SELECT pg_temp.scales_linearly('delete_location',
	'SELECT public.delete_location(98601, false)',
	grow => 'SELECT pg_temp.double_stock_ledger()', measure => 'reads',
	size_query => 'SELECT count(*) FROM stock', max_exponent => 0.5);
-- Keep this third. The helper runs all three small cases before doubling the ledger.
-- The large stocked case is call six, when PostgreSQL can switch to a generic plan.
SELECT pg_temp.scales_linearly('delete_location',
	'SELECT public.delete_location(98602, false)',
	grow => 'SELECT pg_temp.double_stock_ledger()', measure => 'reads',
	size_query => 'SELECT count(*) FROM stock', max_exponent => 0.5);
SELECT pg_temp.exceeds_bound('Negative control: scan stock',
	'SELECT sum(amount) FROM stock',
	grow => 'SELECT pg_temp.double_stock_ledger()', measure => 'reads',
	size_query => 'SELECT count(*) FROM stock', min_exponent => 0.5);
SELECT * FROM pg_temp.scaling_results();

SELECT is(to_jsonb(public.delete_location(98602, false)), '{"ok":false,"code":"VQ002","context":{},"payload":null}'::jsonb,
	'the stocked probe location refuses deletion');

SELECT * FROM finish();
ROLLBACK;
