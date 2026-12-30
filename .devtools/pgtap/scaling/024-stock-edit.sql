BEGIN;
\ir ../lib/scaling.sql
SELECT plan(5);

INSERT INTO locations (id, name) VALUES (98811, 'Original edit shelf'), (98812, 'New edit shelf');
INSERT INTO stock (product_id, amount, stock_id, location_id)
VALUES ((SELECT min(product_id) FROM stock), 2, 'scaling-edit', 98811) RETURNING id AS source_id \gset
CREATE FUNCTION pg_temp.grow_edit_locations() RETURNS void LANGUAGE sql AS $$
	INSERT INTO locations (id, name)
	SELECT id, 'Scaling edit location ' || id
	FROM (SELECT nextval(pg_get_serial_sequence('locations', 'id')) AS id FROM generate_series(1, 2000)) batch;
$$;
SELECT pg_temp.grow_edit_locations();
ANALYZE locations;
ANALYZE stock;
CREATE FUNCTION pg_temp.grow_edit_inputs() RETURNS void LANGUAGE plpgsql AS $$
BEGIN
	PERFORM pg_temp.grow_edit_locations();
	PERFORM pg_temp.double_stock_ledger();
END;
$$;

SELECT pg_temp.scales_linearly('write_stock_edit',
	format('SELECT public.write_stock_edit(%s, 2, NULL, 0, NULL, 98812, NULL, NULL, 0, NULL, NULL, NULL, NULL, NULL, NULL)', :source_id),
	grow => 'SELECT pg_temp.grow_edit_inputs()', measure => 'reads', size_query => 'SELECT count(*) FROM stock', max_exponent => 0.5);
SELECT pg_temp.scales_linearly('write_stock_edit',
	format('SELECT public.write_stock_edit(%s, 2, NULL, 0, NULL, NULL, NULL, NULL, 0, NULL, NULL, NULL, NULL, NULL, NULL)', :source_id),
	grow => 'SELECT pg_temp.grow_edit_inputs()', measure => 'reads', size_query => 'SELECT count(*) FROM stock', max_exponent => 0.5);
-- Supply the absent id from one indexed row so a refusal still has measurable tuple reads.
SELECT pg_temp.scales_linearly('write_stock_edit',
	format('SELECT public.write_stock_edit(%s, 2, NULL, 0, NULL, -id, NULL, NULL, 0, NULL, NULL, NULL, NULL, NULL, NULL) FROM locations WHERE id = 98812', :source_id),
	grow => 'SELECT pg_temp.grow_edit_inputs()', measure => 'reads', size_query => 'SELECT count(*) FROM locations', max_exponent => 0.5);
SELECT pg_temp.exceeds_bound('Negative control: scan locations', 'SELECT sum(id) FROM locations',
	grow => 'SELECT pg_temp.grow_edit_inputs()', measure => 'reads', size_query => 'SELECT count(*) FROM locations', min_exponent => 0.5);
SELECT pg_temp.exceeds_bound('Negative control: scan stock', 'SELECT sum(amount) FROM stock',
	grow => 'SELECT pg_temp.grow_edit_inputs()', measure => 'reads', size_query => 'SELECT count(*) FROM stock', min_exponent => 0.5);
SELECT * FROM pg_temp.scaling_results();

SELECT * FROM finish();
ROLLBACK;
