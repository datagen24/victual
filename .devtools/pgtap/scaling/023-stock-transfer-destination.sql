BEGIN;
\ir ../lib/scaling.sql
SELECT plan(5);

INSERT INTO locations (id, name) VALUES (98811, 'Scaling transfer source'), (98812, 'Scaling transfer destination');
INSERT INTO stock (product_id, amount, stock_id, location_id)
VALUES ((SELECT min(product_id) FROM stock), 2, 'scaling-transfer', 98811) RETURNING id AS source_id \gset
CREATE FUNCTION pg_temp.grow_transfer_locations() RETURNS void LANGUAGE sql AS $$
	INSERT INTO locations (id, name)
	SELECT id, 'Scaling transfer location ' || id
	FROM (SELECT nextval(pg_get_serial_sequence('locations', 'id')) AS id FROM generate_series(1, 2000)) batch;
$$;
SELECT pg_temp.grow_transfer_locations();
ANALYZE locations;
ANALYZE stock;
CREATE FUNCTION pg_temp.grow_transfer_inputs() RETURNS void LANGUAGE plpgsql AS $$
BEGIN
	PERFORM pg_temp.grow_transfer_locations();
	PERFORM pg_temp.double_stock_ledger();
END;
$$;

SELECT pg_temp.scales_linearly('write_stock_transfer_destination',
	format('SELECT public.write_stock_transfer_destination(%s, 98812, NULL, NULL)', :source_id),
	grow => 'SELECT pg_temp.grow_transfer_inputs()', measure => 'reads', size_query => 'SELECT count(*) FROM stock', max_exponent => 0.5);
SELECT pg_temp.scales_linearly('write_stock_transfer_destination',
	format('SELECT public.write_stock_transfer_destination(%s, 98812, NULL, 0.5)', :source_id),
	grow => 'SELECT pg_temp.grow_transfer_inputs()', measure => 'reads', size_query => 'SELECT count(*) FROM stock', max_exponent => 0.5);
-- Read one indexed row to supply the absent id. The failed probe alone fetches zero tuples.
SELECT pg_temp.scales_linearly('write_stock_transfer_destination',
	format('SELECT public.write_stock_transfer_destination(%s, -id, NULL, 0.5) FROM locations WHERE id = 98812', :source_id),
	grow => 'SELECT pg_temp.grow_transfer_inputs()', measure => 'reads', size_query => 'SELECT count(*) FROM locations', max_exponent => 0.5);
SELECT pg_temp.exceeds_bound('Negative control: scan locations', 'SELECT sum(id) FROM locations',
	grow => 'SELECT pg_temp.grow_transfer_inputs()', measure => 'reads', size_query => 'SELECT count(*) FROM locations', min_exponent => 0.5);
SELECT pg_temp.exceeds_bound('Negative control: scan stock', 'SELECT sum(amount) FROM stock',
	grow => 'SELECT pg_temp.grow_transfer_inputs()', measure => 'reads', size_query => 'SELECT count(*) FROM stock', min_exponent => 0.5);
SELECT * FROM pg_temp.scaling_results();

SELECT * FROM finish();
ROLLBACK;
