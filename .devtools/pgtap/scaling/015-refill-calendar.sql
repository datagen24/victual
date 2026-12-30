BEGIN;
\ir ../lib/scaling.sql
SELECT plan(5);

-- Count the input scan as well as the work of a calculation per fill.
CREATE TEMP TABLE fills AS
SELECT DATE '2025-01-01' + i AS filled_on, 30 + i % 61 AS supplied_days
FROM generate_series(1, 512) i;
SELECT pg_temp.scales_linearly('refill_estimate',
	$$SELECT e.* FROM fills f CROSS JOIN LATERAL
		refill_estimate(f.filled_on, f.supplied_days, 'fraction_elapsed', 75, NULL) e$$,
	grow => 'INSERT INTO fills SELECT filled_on + 512, supplied_days FROM fills',
	measure => 'reads', size_query => 'SELECT count(*) FROM fills');
SELECT pg_temp.scales_linearly('refill_status',
	$$SELECT s.* FROM fills f CROSS JOIN LATERAL
		refill_status(f.filled_on + f.supplied_days, 7, DATE '2026-02-01', false) s$$,
	grow => 'INSERT INTO fills SELECT filled_on + 512, supplied_days FROM fills',
	measure => 'reads', size_query => 'SELECT count(*) FROM fills');
SELECT pg_temp.exceeds_bound('Negative control: rescan the fills for every date',
	'SELECT (SELECT count(*) FROM fills other WHERE other.filled_on < f.filled_on) FROM fills f',
	grow => 'INSERT INTO fills SELECT filled_on + 512, supplied_days FROM fills',
	measure => 'reads', size_query => 'SELECT count(*) FROM fills');
SELECT * FROM pg_temp.scaling_results();

SELECT is(pg_temp.read_work($$SELECT * FROM refill_estimate(DATE '2028-01-02', 100, 'fraction_elapsed', 58, NULL)$$),
	0::numeric, 'One estimate reads no table rows');
SELECT is(pg_temp.read_work($$SELECT * FROM refill_status(DATE '2028-02-29', 7, DATE '2028-03-01', false)$$),
	0::numeric, 'One status reads no table rows');
SELECT * FROM finish();
ROLLBACK;
