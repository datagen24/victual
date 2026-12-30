BEGIN;
\ir ../lib/scaling.sql
SELECT plan(3);

SELECT pg_temp.scales_linearly('mqtt_state_stock_dates', 'SELECT * FROM mqtt_state_stock_dates',
	size_query => 'SELECT COUNT(*) FROM stock');
SELECT pg_temp.scales_linearly('mqtt_state_due_counts',
	$$SELECT * FROM mqtt_state_due_counts(DATE '2026-01-01', DATE '2026-01-06')$$,
	measure => 'reads', size_query => 'SELECT COUNT(*) FROM stock');
SELECT pg_temp.exceeds_bound('Negative control: every stock row paired with every other row',
	'SELECT COUNT(*) FROM stock a CROSS JOIN stock b', size_query => 'SELECT COUNT(*) FROM stock');
SELECT * FROM pg_temp.scaling_results();

SELECT * FROM finish();
ROLLBACK;
