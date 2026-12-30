BEGIN;
\ir ../lib/scaling.sql
SELECT plan(6);

CREATE FUNCTION pg_temp.add_default_locations(first_id integer) RETURNS void LANGUAGE sql AS $$
	INSERT INTO locations (id, name)
	SELECT id, 'Scaling default location ' || id FROM generate_series(first_id, first_id + 255) id;
	INSERT INTO products (id, name, location_id, qu_id_purchase, qu_id_stock)
	SELECT id, 'Scaling default product ' || id, id, 2, 2 FROM generate_series(first_id, first_id + 255) id;
	ANALYZE locations;
	ANALYZE products;
$$;
SELECT pg_temp.add_default_locations(97000);
CREATE FUNCTION pg_temp.grow_default_inputs() RETURNS void LANGUAGE plpgsql AS $$
BEGIN
	PERFORM pg_temp.add_default_locations(97256);
	PERFORM pg_temp.double_stock_ledger();
	ANALYZE stock;
	ANALYZE stock_log;
END;
$$;

SELECT pg_temp.scales_linearly('insert_stock_at_default',
	$$SELECT public.insert_stock_at_default(97000, 2, NULL, NULL, 'default-scaling', NULL, 0, NULL, NULL, 0, NULL, NULL, NULL, NULL, NULL)$$,
	grow => 'SELECT pg_temp.grow_default_inputs()', measure => 'reads', size_query => 'SELECT count(*) FROM stock', max_exponent => 0.5);
-- The indexed input supplies a measurable read when the product lookup finds no row.
SELECT pg_temp.scales_linearly('insert_stock_at_default',
	$$SELECT public.insert_stock_at_default(-id, 2, NULL, NULL, 'absent-default-scaling', NULL, 0, NULL, NULL, 0, NULL, NULL, NULL, NULL, NULL)
		FROM products WHERE id = 97000$$,
	grow => 'SELECT pg_temp.grow_default_inputs()', measure => 'reads', size_query => 'SELECT count(*) FROM products', max_exponent => 0.5);
SELECT pg_temp.exceeds_bound('Negative control: scan products', 'SELECT sum(id) FROM products',
	grow => 'SELECT pg_temp.grow_default_inputs()', measure => 'reads', size_query => 'SELECT count(*) FROM products', min_exponent => 0.5);
SELECT pg_temp.exceeds_bound('Negative control: scan locations', 'SELECT sum(id) FROM locations',
	grow => 'SELECT pg_temp.grow_default_inputs()', measure => 'reads', size_query => 'SELECT count(*) FROM locations', min_exponent => 0.5);
SELECT pg_temp.exceeds_bound('Negative control: scan stock', 'SELECT sum(amount) FROM stock',
	grow => 'SELECT pg_temp.grow_default_inputs()', measure => 'reads', size_query => 'SELECT count(*) FROM stock', min_exponent => 0.5);
SELECT pg_temp.exceeds_bound('Negative control: scan stock history', 'SELECT sum(amount) FROM stock_log',
	grow => 'SELECT pg_temp.grow_default_inputs()', measure => 'reads', size_query => 'SELECT count(*) FROM stock_log', min_exponent => 0.5);
SELECT * FROM pg_temp.scaling_results();

SELECT * FROM finish();
ROLLBACK;
