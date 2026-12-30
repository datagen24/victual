BEGIN;
\ir ../lib/scaling.sql
SELECT plan(4);

-- Each block adds 32 active, 32 inactive and 64 missing flagged products.
CREATE FUNCTION pg_temp.add_flagged_products(first_id integer) RETURNS void LANGUAGE sql AS $$
	WITH added AS (
		INSERT INTO products (id, name, location_id, qu_id_stock, qu_id_purchase, active)
		SELECT i, 'MQTT flag ' || i, 2, 2, 2, i % 2 FROM generate_series(first_id, first_id + 63) i
		RETURNING id
	)
	INSERT INTO mqtt_product_entities (product_id)
	SELECT id * sign FROM added CROSS JOIN (VALUES (1), (-1)) direction(sign);
	ANALYZE products;
	ANALYZE mqtt_product_entities;
$$;

DELETE FROM mqtt_product_entities;
SELECT pg_temp.add_flagged_products(97000);
SELECT is((SELECT count(*) FROM mqtt_state_orphaned_flags), 96::bigint,
	'The fixture includes inactive and missing flags alongside active opt-ins');

CREATE FUNCTION pg_temp.orphaned_flag_relations() RETURNS SETOF text LANGUAGE plpgsql AS $$
DECLARE
	plan jsonb;
BEGIN
	EXECUTE 'EXPLAIN (ANALYZE, FORMAT JSON) SELECT product_id FROM mqtt_state_orphaned_flags' INTO plan;
	RETURN QUERY SELECT DISTINCT node->>'Relation Name'
	FROM jsonb_path_query(plan, 'strict $.**') node
	WHERE node ? 'Relation Name' AND (node->>'Actual Loops')::integer > 0;
END;
$$;
SELECT set_eq($$SELECT * FROM pg_temp.orphaned_flag_relations()$$, $$VALUES ('mqtt_product_entities'::text), ('products')$$,
	'The publisher reads only the flags and products on the populated stock ledger');

SELECT pg_temp.scales_linearly('mqtt_state_orphaned_flags', 'SELECT product_id FROM mqtt_state_orphaned_flags',
	grow => 'SELECT pg_temp.add_flagged_products(97064)', size_query => 'SELECT count(*) FROM mqtt_product_entities');
SELECT pg_temp.exceeds_bound('Negative control: compare every flag with every fixture product',
	'SELECT count(*) FROM mqtt_product_entities CROSS JOIN products WHERE products.id BETWEEN 97000 AND 97127',
	grow => 'SELECT pg_temp.add_flagged_products(97064)', size_query => 'SELECT count(*) FROM mqtt_product_entities');
SELECT * FROM pg_temp.scaling_results();

SELECT * FROM finish();
ROLLBACK;
