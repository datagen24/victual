BEGIN;
\ir ../lib/scaling.sql

SELECT plan(5);

-- Include an absent stock key. A sequential scan could otherwise satisfy the first match cheaply.
INSERT INTO locations (id, name) VALUES (98601, 'Scaling delete target');
SELECT is((SELECT count(*) FROM stock WHERE location_id = 98601), 0::bigint, 'no stock references the probe location');

SELECT pg_temp.scales_linearly('delete_location',
	'SELECT public.delete_location(98601, true)',
	grow => 'SELECT pg_temp.double_stock_ledger()', measure => 'reads',
	size_query => 'SELECT count(*) FROM stock', max_exponent => 0.5);
SELECT pg_temp.scales_linearly('delete_location',
	'SELECT public.delete_location(98601, false)',
	grow => 'SELECT pg_temp.double_stock_ledger()', measure => 'reads',
	size_query => 'SELECT count(*) FROM stock', max_exponent => 0.5);
SELECT pg_temp.scales_linearly('delete_location',
	format('SELECT public.delete_location(%s, false)', (SELECT location_id FROM stock WHERE location_id IS NOT NULL LIMIT 1)),
	grow => 'SELECT pg_temp.double_stock_ledger()', measure => 'reads',
	size_query => 'SELECT count(*) FROM stock', max_exponent => 0.5);
SELECT pg_temp.exceeds_bound('Negative control: scan stock',
	'SELECT sum(amount) FROM stock',
	grow => 'SELECT pg_temp.double_stock_ledger()', measure => 'reads',
	size_query => 'SELECT count(*) FROM stock', min_exponent => 0.5);
SELECT * FROM pg_temp.scaling_results();

SELECT * FROM finish();
ROLLBACK;
