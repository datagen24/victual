BEGIN;
\ir ../lib/scaling.sql
SELECT plan(4);

INSERT INTO users (id, username, password) VALUES (98701, 'scale-refill-date-owner', 'fixture');
INSERT INTO consumption_recipes (id, owner_user_id, name) VALUES
	(98701, 98701, 'Live date'), (98702, 98701, 'No live date');
INSERT INTO consumption_refill_fills (id, recipe_id, filled_on) VALUES (98701, 98701, '2026-03-01'), (98702, 98702, '2026-03-01');
CREATE FUNCTION pg_temp.add_ended_dates() RETURNS void LANGUAGE sql AS $$
	INSERT INTO consumption_refill_dates (recipe_id, fill_id, reorder_on, ended_at, ended_reason)
	SELECT 98701 + n % 2, 98701 + n % 2, DATE '2026-03-10', now(), 'replaced' FROM generate_series(1, 2000) n;
$$;
SELECT pg_temp.add_ended_dates();
INSERT INTO consumption_refill_dates (recipe_id, fill_id, reorder_on) VALUES (98701, 98701, '2026-03-11');
ANALYZE consumption_refill_dates;

SELECT pg_temp.scales_linearly('replace_refill_date',
	$$SELECT public.replace_refill_date(98701, 98701, '2026-03-12')$$,
	grow => 'SELECT pg_temp.add_ended_dates()', measure => 'reads',
	size_query => 'SELECT count(*) FROM consumption_refill_dates', max_exponent => 0.5);
SELECT pg_temp.scales_linearly('replace_refill_date',
	$$SELECT public.replace_refill_date(98701, NULL, NULL)$$,
	grow => 'SELECT pg_temp.add_ended_dates()', measure => 'reads',
	size_query => 'SELECT count(*) FROM consumption_refill_dates', max_exponent => 0.5);
SELECT pg_temp.scales_linearly('replace_refill_date',
	$$SELECT public.replace_refill_date(98702, 98702, '2026-03-12')$$,
	grow => 'SELECT pg_temp.add_ended_dates()', measure => 'reads',
	size_query => 'SELECT count(*) FROM consumption_refill_dates', max_exponent => 0.5);
SELECT pg_temp.exceeds_bound('Negative control: scan refill date history',
	'SELECT sum(id) FROM consumption_refill_dates',
	grow => 'SELECT pg_temp.add_ended_dates()', measure => 'reads',
	size_query => 'SELECT count(*) FROM consumption_refill_dates', min_exponent => 0.5);
SELECT * FROM pg_temp.scaling_results();

SELECT * FROM finish();
ROLLBACK;
