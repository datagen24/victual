BEGIN;
\ir ../lib/scaling.sql
SELECT plan(4);

-- Force both the successful lookup and the absent key to search a growing location table.
INSERT INTO locations (id, name) VALUES (98801, 'Scaling purchase destination');
INSERT INTO quantity_units (id, name, name_plural) VALUES (98801, 'Scaling purchase unit', 'Scaling purchase units');
INSERT INTO products (id, name, location_id, qu_id_purchase, qu_id_stock) VALUES (98801, 'Scaling purchase product', 98801, 98801, 98801);
CREATE FUNCTION pg_temp.grow_locations() RETURNS void LANGUAGE sql AS $$
	INSERT INTO locations (id, name)
	SELECT id, 'Scaling purchase location ' || id
	FROM (SELECT nextval(pg_get_serial_sequence('locations', 'id')) AS id FROM generate_series(1, 2000)) batch;
$$;
SELECT pg_temp.grow_locations();
ANALYZE locations;

SELECT pg_temp.scales_linearly('insert_stock_addition',
	$$SELECT public.insert_stock_addition(98801, 2, NULL, NULL, 'scaling-explicit', NULL, 98801, NULL, NULL)$$,
	grow => 'SELECT pg_temp.grow_locations()', measure => 'reads', size_query => 'SELECT count(*) FROM locations', max_exponent => 0.5);
SELECT pg_temp.scales_linearly('insert_stock_addition',
	$$SELECT public.insert_stock_addition(98801, 2, NULL, NULL, 'scaling-default', NULL, NULL, NULL, NULL)$$,
	grow => 'SELECT pg_temp.grow_locations()', measure => 'reads', size_query => 'SELECT count(*) FROM locations', max_exponent => 0.5);
-- Derive the absent key from one indexed row. A failed index probe alone fetches zero tuples.
SELECT pg_temp.scales_linearly('insert_stock_addition',
	$$SELECT public.insert_stock_addition(98801, 2, NULL, NULL, 'scaling-missing', NULL, -id, NULL, NULL)
	  FROM locations WHERE id = 98801$$,
	grow => 'SELECT pg_temp.grow_locations()', measure => 'reads', size_query => 'SELECT count(*) FROM locations', max_exponent => 0.5);
SELECT pg_temp.exceeds_bound('Negative control: scan locations',
	'SELECT sum(id) FROM locations',
	grow => 'SELECT pg_temp.grow_locations()', measure => 'reads', size_query => 'SELECT count(*) FROM locations', min_exponent => 0.5);
SELECT * FROM pg_temp.scaling_results();

SELECT * FROM finish();
ROLLBACK;
