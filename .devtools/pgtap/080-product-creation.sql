-- @runs-as: application
BEGIN;
SELECT plan(16);

SELECT ok(NOT prosecdef AND provolatile = 'v' AND NOT proisstrict AND NOT proretset
	AND prorettype = 'victual_auth.domain_result'::regtype, 'product creation returns a single invoker result')
FROM pg_proc WHERE oid = 'public.create_product_with_numbers'::regproc;
SELECT ok(NOT has_function_privilege(:'second_login', 'public.create_product_with_numbers'::regproc, 'EXECUTE'),
	'an unrelated login cannot create a product through the operation');

-- A new or renamed CHECK preceding tare requires a review of the refusal order.
SELECT results_eq($$SELECT conname::text COLLATE "default" FROM pg_constraint WHERE conrelid = 'public.products'::regclass AND contype = 'c'
	AND conname::text COLLATE "C" <= 'products_tare_weight_finite' ORDER BY conname::text COLLATE "C"$$,
	$$VALUES ('products_active_check'), ('products_auto_reprint_stock_label_check'), ('products_calories_finite'),
	('products_default_purchase_price_type_check'), ('products_disable_open_check'), ('products_due_type_check'),
	('products_hide_on_stock_overview_check'), ('products_min_stock_amount_finite'), ('products_move_on_open_check'),
	('products_no_own_stock_check'), ('products_quick_consume_amount_finite'), ('products_quick_open_amount_finite'),
	('products_quick_refill_amount_finite'), ('products_should_not_be_frozen_check'), ('products_tare_weight_finite')$$,
	'the finite validation covers every CHECK through the last finite column');
SELECT throws_ok($$SELECT public.create_product_with_numbers('[]')$$, '22023', NULL, 'the operation requires a numeric product field');
SELECT throws_ok($$SELECT public.create_product_with_numbers('{"id":7,"calories":"heavy"}')$$,
	'22023', NULL, 'server-owned fields are refused before casting supplied values');
SELECT throws_ok($$SELECT public.create_product_with_numbers('{"CALORIES":"other","calories":"heavy"}')$$,
	'22023', NULL, 'unknown fields are refused before casting supplied values');
SELECT throws_ok($$SELECT public.create_product_with_numbers('{"calories":[1]}')$$,
	'22023', NULL, 'nested values cannot be assigned by this scalar operation');

INSERT INTO locations (id, name) VALUES (98760, 'Product creation shelf');
INSERT INTO quantity_units (id, name, name_plural) VALUES (98760, 'Creation unit', 'Creation units');
CREATE FUNCTION pg_temp.make_product(fields jsonb) RETURNS victual_auth.domain_result LANGUAGE sql AS $$
	SELECT public.create_product_with_numbers(
		'{"name":"Created product","location_id":98760,"qu_id_purchase":98760,"qu_id_stock":98760}'::jsonb || fields);
$$;

SELECT to_jsonb(pg_temp.make_product('{"calories":null,"min_stock_amount":"0.3125"}')) AS created \gset
SELECT is(:'created'::jsonb, jsonb_build_object('ok', true, 'code', NULL, 'context', '{}'::jsonb, 'payload',
	(SELECT id FROM products WHERE name = 'Created product')), 'creation returns the actual product id');
SELECT results_eq($$SELECT min_stock_amount, calories, quick_refill_amount, qu_id_consume, qu_id_price
	FROM products WHERE name = 'Created product'$$,
	$$VALUES (0.3125::float8, NULL::float8, 1::float8, 98760, 98760)$$, 'column defaults and the unit triggers still run');
SELECT is(to_jsonb(pg_temp.make_product('{"calories":"NaN","due_type":4}')),
	'{"ok":false,"code":"VQ003","context":{"column":"calories"},"payload":null}'::jsonb, 'calories comes before due type and duplicate name');
SELECT throws_ok($$SELECT pg_temp.make_product('{"calories":"NaN","due_type":"heavy"}')$$,
	'22P02', NULL, 'value conversion precedes the finite checks');
SELECT throws_ok($$SELECT pg_temp.make_product('{"calories":"NaN","active":2}')$$,
	'23514', NULL, 'the active check remains authoritative before calories');
SELECT throws_ok($$SELECT pg_temp.make_product('{"calories":"NaN","default_best_before_days":null}')$$,
	'23502', NULL, 'a mandatory column rejects explicit null before CHECKs');
SELECT throws_ok($$INSERT INTO products (name, location_id, qu_id_purchase, qu_id_stock, calories)
	VALUES ('Direct creation', 98760, 98760, 98760, 'NaN')$$, '23514', NULL, 'direct inserts still reach the finite constraint');

DELETE FROM label_import_state WHERE id = 1;
SELECT throws_ok($$SELECT pg_temp.make_product('{"calories":"NaN"}')$$, '23502', NULL,
	'a missing import epoch still fails at the mandatory default');
SELECT is((SELECT count(*) FROM products WHERE name = 'Created product'), 1::bigint, 'only the accepted product was inserted');

SELECT * FROM finish();
ROLLBACK;
