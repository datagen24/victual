BEGIN;
SELECT plan(7);

DELETE FROM mqtt_product_entities;
SELECT is_empty('SELECT * FROM mqtt_state_orphaned_flags', 'An empty opt-in table has no orphaned flags');

INSERT INTO products (id, name, location_id, qu_id_stock, qu_id_purchase, active, hide_on_stock_overview)
VALUES (90710, 'Hidden', 2, 2, 2, 1, 1), (90711, 'Empty', 2, 2, 2, 1, 0),
	(90712, 'Inactive', 2, 2, 2, 0, 0), (90713, 'Inactive without a flag', 2, 2, 2, 0, 0);
INSERT INTO mqtt_product_entities (product_id) VALUES (90719), (90710), (90712), (90718), (90711);

SELECT columns_are('public', 'mqtt_state_orphaned_flags', ARRAY['product_id'],
	'Only the product ID is exposed');
SELECT col_type_is('public', 'mqtt_state_orphaned_flags', 'product_id', 'integer', 'Product IDs are integers');

-- A merge anti-join may process flags in product ID order. The CLI returns the original scan order.
SET LOCAL enable_hashjoin = off;
SET LOCAL enable_nestloop = off;
SELECT results_eq($$SELECT product_id FROM mqtt_state_orphaned_flags$$,
	$$WITH original AS MATERIALIZED (SELECT * FROM mqtt_product_entities)
		SELECT product_id FROM original WHERE product_id IN (90712, 90718, 90719)$$,
	'Only flags on missing or inactive products are returned, in flag encounter order');

SELECT 'mqtt_orphan_flags_probe_' || pg_backend_pid() AS reader \gset
CREATE ROLE :"reader" NOLOGIN;
GRANT USAGE ON SCHEMA public TO :"reader";
GRANT SELECT ON mqtt_state_orphaned_flags TO :"reader";
SELECT ok(NOT EXISTS (
	SELECT FROM unnest(ARRAY['mqtt_product_entities', 'products', 'stock', 'user_settings', 'user_settings_defaults']) source
	WHERE has_any_column_privilege(:'reader', source, 'SELECT')
), 'The reader has no column grants on flags, products, stock prices or settings');
SET LOCAL ROLE :"reader";
SELECT array_agg(product_id ORDER BY product_id) AS ids FROM mqtt_state_orphaned_flags \gset restricted_
DO $$
DECLARE
	statement text;
	allowed text[] := '{}';
BEGIN
	FOREACH statement IN ARRAY ARRAY['SELECT product_id FROM public.mqtt_product_entities',
		'SELECT active FROM public.products', 'SELECT price FROM public.stock'] LOOP
		BEGIN
			EXECUTE statement;
			allowed := array_append(allowed, statement);
		EXCEPTION WHEN insufficient_privilege THEN
			NULL;
		END;
	END LOOP;
	PERFORM set_config('mqtt_flags_test.allowed_reads', allowed::text, true);
END;
$$;
RESET ROLE;
SELECT is(:'restricted_ids'::integer[], ARRAY[90712, 90718, 90719], 'The restricted reader receives all three orphan IDs');
SELECT is(current_setting('mqtt_flags_test.allowed_reads'), '{}',
	'Direct queries for the flag, product and price columns all fail with insufficient privilege');

SELECT * FROM finish();
ROLLBACK;
