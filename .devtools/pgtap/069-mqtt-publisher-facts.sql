BEGIN;
SELECT plan(8);

DELETE FROM stock;
DELETE FROM shopping_list;
DELETE FROM mqtt_product_entities;
INSERT INTO products (id, name, location_id, qu_id_stock, qu_id_purchase, hide_on_stock_overview, active)
VALUES (90690, 'Dated parent', 2, 2, 2, 0, 1), (90691, 'Hidden', 2, 2, 2, 1, 1),
	(90692, 'Empty', 2, 2, 2, 0, 1), (90693, 'Inactive', 2, 2, 2, 0, 0);
INSERT INTO products (id, name, location_id, qu_id_stock, qu_id_purchase, parent_product_id)
VALUES (90694, 'Dated child', 2, 2, 2, 90690);
INSERT INTO stock (product_id, location_id, amount, stock_id, best_before_date, price)
VALUES (90690, 2, 2.5, 'mqtt-parent', '2032-01-01', 8.75),
	(90691, 2, 4, 'mqtt-hidden', '2030-01-01', 12), (90694, 2, 1.25, 'mqtt-child', '2031-01-01', 10);
INSERT INTO mqtt_product_entities (product_id) VALUES (90690), (90691), (90692), (90693), (91999);
INSERT INTO shopping_list (product_id, amount, qu_id, note, done)
VALUES (90691, 0.75, 2, 'Private note', 1), (NULL, 2, NULL, 'Only a note', 0);

SELECT results_eq(
	$$SELECT product_id, product_name, amount, best_before_date, opted_in FROM mqtt_state_products ORDER BY product_id$$,
	$$VALUES (90690, 'Dated parent', 2.5::float8, DATE '2031-01-01', true),
		(90691, 'Hidden', 0, NULL, true), (90692, 'Empty', 0, NULL, true),
		(90694, 'Dated child', 1.25, DATE '2031-01-01', false)$$,
	'Active opt-ins include empty and hidden products; public stock carries the family date and own amount');
SELECT results_eq(
	$$SELECT product_id, product_name, amount, position FROM mqtt_state_shopping_list ORDER BY position$$,
	$$VALUES (90691, 'Hidden', 0.75::float8, 1::bigint), (NULL, NULL, 2, 2)$$,
	'Shopping facts preserve completed items and anonymous note-only entries without their notes');
SELECT results_eq(
	$$SELECT attname::text COLLATE "default" FROM pg_attribute WHERE attrelid = 'mqtt_state_products'::regclass
		AND attnum > 0 AND NOT attisdropped ORDER BY attnum$$,
	$$VALUES ('product_id'), ('product_name'), ('amount'), ('qu_stock_name'), ('best_before_date'), ('opted_in')$$,
	'Product facts expose only the fields used by the two product topics');
SELECT results_eq(
	$$SELECT attname::text COLLATE "default" FROM pg_attribute WHERE attrelid = 'mqtt_state_shopping_list'::regclass
		AND attnum > 0 AND NOT attisdropped ORDER BY attnum$$,
	$$VALUES ('shopping_list_id'), ('product_id'), ('product_name'), ('amount'), ('qu_name'), ('position')$$,
	'Shopping facts expose only the item fields and their order');

SELECT 'mqtt_facts_probe_' || pg_backend_pid() AS reader \gset
CREATE ROLE :"reader" NOLOGIN;
GRANT USAGE ON SCHEMA public TO :"reader";
GRANT SELECT ON mqtt_state_products, mqtt_state_shopping_list TO :"reader";
SELECT ok(NOT EXISTS (
	SELECT 1 FROM unnest(ARRAY['stock', 'stock_current', 'uihelper_stock_current_overview', 'uihelper_shopping_list',
		'shopping_list', 'products', 'user_settings', 'user_settings_defaults']) source
	WHERE has_any_column_privilege(:'reader', source, 'SELECT')
), 'The restricted reader has no access to the source tables, private views or user settings');
SET LOCAL ROLE :"reader";
SELECT sum(amount) AS total, count(*) FILTER (WHERE opted_in) AS flags FROM mqtt_state_products \gset restricted_
SELECT sum(amount) AS items FROM mqtt_state_shopping_list \gset restricted_
RESET ROLE;
SELECT is(:'restricted_total'::float8, 3.75::float8, 'The reader can obtain the stock facts');
SELECT is(:'restricted_flags'::bigint, 3::bigint, 'The reader can identify the three live opt-ins');
SELECT is(:'restricted_items'::float8, 2.75::float8, 'The reader can obtain the complete shopping list');

SELECT * FROM finish();
ROLLBACK;
