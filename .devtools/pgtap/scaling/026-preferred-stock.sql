BEGIN;
\ir ../lib/scaling.sql
SELECT plan(6);

CREATE FUNCTION pg_temp.add_preferred_defaults(first_id integer) RETURNS void LANGUAGE sql AS $$
	INSERT INTO locations (id, name)
	SELECT id, 'Preferred shelf ' || id FROM generate_series(first_id, first_id + 255) id;
	INSERT INTO products (id, name, location_id, qu_id_purchase, qu_id_stock)
	SELECT id, 'Preferred product ' || id, id, 2, 2 FROM generate_series(first_id, first_id + 255) id;
	ANALYZE locations;
	ANALYZE products;
$$;
SELECT pg_temp.add_preferred_defaults(97000);
INSERT INTO stock (product_id, stock_id, amount, location_id) VALUES (97000, 'occupied-id', 1, 97000) RETURNING id AS occupied_id \gset
ANALYZE stock;
CREATE FUNCTION pg_temp.grow_preferred_inputs() RETURNS void LANGUAGE plpgsql AS $$
BEGIN
	PERFORM pg_temp.add_preferred_defaults(97256);
	PERFORM pg_temp.double_stock_ledger();
	ANALYZE stock;
	ANALYZE stock_log;
END;
$$;

SELECT pg_temp.scales_linearly('insert_preferred_stock_at_default',
	$$SELECT public.insert_preferred_stock_at_default(-98822, 97000, 1, NULL, NULL, 'preferred', NULL, 0, NULL, NULL, 0, NULL, NULL, NULL, NULL, NULL)$$,
	grow => 'SELECT pg_temp.grow_preferred_inputs()', measure => 'reads', size_query => 'SELECT count(*) FROM stock', max_exponent => 0.5);
SELECT pg_temp.scales_linearly('insert_preferred_stock_at_default',
	format($$SELECT public.insert_preferred_stock_at_default(%s, 97000, 1, NULL, NULL, 'occupied', NULL, 0, NULL, NULL, 0, NULL, NULL, NULL, NULL, NULL)$$, :occupied_id),
	grow => 'SELECT pg_temp.grow_preferred_inputs()', measure => 'reads', size_query => 'SELECT count(*) FROM stock', max_exponent => 0.5);
SELECT pg_temp.exceeds_bound('Negative control: scan products', 'SELECT sum(id) FROM products',
	grow => 'SELECT pg_temp.grow_preferred_inputs()', measure => 'reads', size_query => 'SELECT count(*) FROM products', min_exponent => 0.5);
SELECT pg_temp.exceeds_bound('Negative control: scan locations', 'SELECT sum(id) FROM locations',
	grow => 'SELECT pg_temp.grow_preferred_inputs()', measure => 'reads', size_query => 'SELECT count(*) FROM locations', min_exponent => 0.5);
SELECT pg_temp.exceeds_bound('Negative control: scan stock', 'SELECT sum(amount) FROM stock',
	grow => 'SELECT pg_temp.grow_preferred_inputs()', measure => 'reads', size_query => 'SELECT count(*) FROM stock', min_exponent => 0.5);
SELECT pg_temp.exceeds_bound('Negative control: scan stock history', 'SELECT sum(amount) FROM stock_log',
	grow => 'SELECT pg_temp.grow_preferred_inputs()', measure => 'reads', size_query => 'SELECT count(*) FROM stock_log', min_exponent => 0.5);
SELECT * FROM pg_temp.scaling_results();

SELECT * FROM finish();
ROLLBACK;
