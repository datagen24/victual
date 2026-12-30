BEGIN;
\ir ../lib/scaling.sql
SELECT plan(3);

INSERT INTO users (id, username, password) VALUES (98601, 'scale-refill-owner', 'fixture'), (98602, 'scale-refill-reader', 'fixture');

-- Each batch adds 256 visible recipes, half owned and half shared, with two fills
-- per recipe. Half of the reader's due notices have already been acknowledged.
CREATE FUNCTION pg_temp.add_refills() RETURNS void LANGUAGE plpgsql AS $$
DECLARE
	first_id integer := GREATEST(98610, (SELECT COALESCE(max(id), 0) + 1 FROM consumption_recipes));
BEGIN
	INSERT INTO consumption_recipes (id, owner_user_id, name)
	SELECT first_id + n, 98601 + n % 2, 'Scale refill ' || (first_id + n) FROM generate_series(0, 255) n;
	INSERT INTO consumption_recipe_shares (recipe_id, user_id)
	SELECT id, 98602 FROM consumption_recipes WHERE id >= first_id AND owner_user_id = 98601;
	INSERT INTO consumption_refill_fills (recipe_id, filled_on, supplied_days)
	SELECT id, filled_on, 30 FROM consumption_recipes CROSS JOIN (VALUES (DATE '2027-01-01'), (DATE '2028-01-01')) f(filled_on)
	WHERE id >= first_id;
	INSERT INTO consumption_refill_acks (recipe_id, user_id, kind, reorder_date)
	SELECT id, 98602, 'due', DATE '2028-01-17' FROM consumption_recipes WHERE id >= first_id AND id % 2 = 0;
	ANALYZE consumption_recipes;
	ANALYZE consumption_recipe_shares;
	ANALYZE consumption_refill_fills;
	ANALYZE consumption_refill_acks;
END;
$$;
SELECT pg_temp.add_refills();

SELECT pg_temp.scales_linearly('refill_states',
	$$SELECT * FROM public.refill_states(98602, '2028-02-29', ARRAY(SELECT id FROM consumption_recipes WHERE id >= 98610), 7, false)$$,
	grow => 'SELECT pg_temp.add_refills()', measure => 'reads', size_query => 'SELECT count(*) FROM consumption_refill_fills');
SELECT pg_temp.scales_linearly('refill_states',
	$$SELECT * FROM public.refill_states(98602, '2028-02-29', ARRAY(SELECT id FROM consumption_recipes WHERE id >= 98610), 7, true)$$,
	grow => 'SELECT pg_temp.add_refills()', measure => 'reads', size_query => 'SELECT count(*) FROM consumption_refill_fills');
SELECT pg_temp.exceeds_bound('Negative control: rescan fill history for every recipe',
	$$SELECT (SELECT count(*) FROM consumption_refill_fills f WHERE f.recipe_id + 0 <= r.id) FROM consumption_recipes r WHERE r.id >= 98610$$,
	grow => 'SELECT pg_temp.add_refills()', measure => 'reads', size_query => 'SELECT count(*) FROM consumption_refill_fills');
SELECT * FROM pg_temp.scaling_results();
SELECT * FROM finish();
ROLLBACK;
