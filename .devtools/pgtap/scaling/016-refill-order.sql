BEGIN;
\ir ../lib/scaling.sql
SELECT plan(3);

INSERT INTO users (id, username, password) VALUES (98671, 'scale-refill-owner', 'fixture');
INSERT INTO consumption_recipes (id, owner_user_id, name) VALUES
	(98671, 98671, 'Refill without open order'), (98672, 98671, 'Refill with open order');

CREATE FUNCTION pg_temp.add_closed_orders() RETURNS void LANGUAGE sql AS $$
	INSERT INTO consumption_refill_orders (recipe_id, ordered_on, state, closed_at)
	SELECT 98671 + n % 2, DATE '2026-03-10', 'cancelled', now() FROM generate_series(1, 2000) n;
$$;
SELECT pg_temp.add_closed_orders();
INSERT INTO consumption_refill_orders (recipe_id, ordered_on) VALUES (98672, '2026-03-11');
ANALYZE consumption_refill_orders;

SELECT pg_temp.scales_linearly('record_refill_order',
	$$SELECT public.record_refill_order(98671, '2026-03-12')$$,
	grow => 'SELECT pg_temp.add_closed_orders()', measure => 'reads',
	size_query => 'SELECT count(*) FROM consumption_refill_orders', max_exponent => 0.5);
SELECT pg_temp.scales_linearly('record_refill_order',
	$$SELECT public.record_refill_order(98672, '2026-03-12')$$,
	grow => 'SELECT pg_temp.add_closed_orders()', measure => 'reads',
	size_query => 'SELECT count(*) FROM consumption_refill_orders', max_exponent => 0.5);
SELECT pg_temp.exceeds_bound('Negative control: scan refill order history',
	'SELECT sum(id) FROM consumption_refill_orders',
	grow => 'SELECT pg_temp.add_closed_orders()', measure => 'reads',
	size_query => 'SELECT count(*) FROM consumption_refill_orders', min_exponent => 0.5);
SELECT * FROM pg_temp.scaling_results();

SELECT * FROM finish();
ROLLBACK;
