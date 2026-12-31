-- @runs-as: application
BEGIN;
SELECT plan(28);

SELECT ok(NOT prosecdef AND provolatile = 'v' AND NOT proisstrict AND NOT proretset
	AND prorettype = 'victual_auth.domain_result'::regtype, 'product number edits return the domain result as an invoker')
FROM pg_proc WHERE oid = 'public.update_product_numbers'::regproc;
SELECT ok(NOT has_function_privilege(:'second_login', 'public.update_product_numbers'::regproc, 'EXECUTE')
	AND NOT has_function_privilege(:'second_login', 'public.assert_product_nesting_level'::regproc, 'EXECUTE'),
	'an unrelated login cannot execute the product operations');

INSERT INTO locations (name) VALUES ('product number location') RETURNING id AS location_id \gset
INSERT INTO quantity_units (name) VALUES ('product number unit') RETURNING id AS unit_id \gset
INSERT INTO products (name, location_id, qu_id_purchase, qu_id_stock, min_stock_amount)
VALUES ('product numbers', :location_id, :unit_id, :unit_id, 3) RETURNING id AS product_id \gset

SELECT is(to_jsonb(public.update_product_numbers(:product_id, '{"calories":"-12.5","tare_weight":"3.25"}')),
	'{"ok":true,"code":null,"context":{},"payload":true}'::jsonb, 'a numeric edit succeeds');
SELECT results_eq(format('SELECT calories, tare_weight, min_stock_amount FROM products WHERE id = %s', :product_id),
	$$VALUES (-12.5::double precision, 3.25::double precision, 3::double precision)$$, 'the edit preserves omitted fields');
SELECT is(to_jsonb(public.update_product_numbers(:product_id, '{"calories":null}')),
	'{"ok":true,"code":null,"context":{},"payload":true}'::jsonb, 'calories can be cleared');
SELECT ok(calories IS NULL AND tare_weight = 3.25, 'clearing calories leaves tare intact') FROM products WHERE id = :product_id;

SELECT is(to_jsonb(public.update_product_numbers(:product_id, '{"calories":"NaN","quick_open_amount":"-Infinity"}')),
	'{"ok":false,"code":"VQ003","context":{"column":"calories"},"payload":null}'::jsonb, 'the first failed CHECK names calories');
SELECT is(to_jsonb(public.update_product_numbers(:product_id, '{"min_stock_amount":"Infinity","tare_weight":"NaN"}')),
	'{"ok":false,"code":"VQ003","context":{"column":"min_stock_amount"},"payload":null}'::jsonb, 'the minimum precedes tare');
SELECT throws_ok(format('SELECT public.update_product_numbers(%s, %L)', :product_id, '{"calories":"NaN","quick_open_amount":null}'),
	'23502', NULL, 'a missing mandatory amount precedes the finite refusal');
SELECT throws_ok(format('SELECT public.update_product_numbers(%s, %L)', :product_id, '{"calories":"NaN","tare_weight":"heavy"}'),
	'22P02', NULL, 'malformed input precedes the finite refusal');
SELECT throws_ok(format('SELECT public.update_product_numbers(%s, %L)', :product_id, '{"name":"other"}'),
	'22023', NULL, 'a text-only edit is outside this operation');
SELECT throws_ok(format('SELECT public.update_product_numbers(%s, %L)', :product_id, '[]'),
	'22023', NULL, 'the operation requires an object');
SELECT is(to_jsonb(public.update_product_numbers(:product_id, '{}')),
	'{"ok":true,"code":null,"context":{},"payload":true}'::jsonb, 'an empty update succeeds');
SELECT is(to_jsonb(public.update_product_numbers(-1234567, '{"tare_weight":"NaN"}')),
	'{"ok":true,"code":null,"context":{},"payload":true}'::jsonb, 'an update after deletion affects zero rows');
SELECT throws_ok(format('UPDATE products SET tare_weight = %L WHERE id = %s', 'Infinity', :product_id),
	'23514', NULL, 'direct writes still reach the finite CHECK');
SELECT is((SELECT name FROM products WHERE id = :product_id), 'product numbers', 'refusals preserved the name');
SELECT results_eq(format('SELECT calories, tare_weight, min_stock_amount FROM products WHERE id = %s', :product_id),
	$$VALUES (NULL::double precision, 3.25::double precision, 3::double precision)$$, 'refusals preserved all numeric changes');

INSERT INTO products (name, location_id, qu_id_purchase, qu_id_stock)
VALUES ('occupied product name', :location_id, :unit_id, :unit_id);

SELECT is(to_jsonb(public.update_product_numbers(:product_id,
	$json$ {"name":"Élodie's chèvre","description":"chèvre & poivre","picture_file_name":"Jo's chèvre.png","calories":"4.5"} $json$)),
	'{"ok":true,"code":null,"context":{},"payload":true}'::jsonb, 'name, description and picture can change with calories');
SELECT results_eq(format('SELECT name, description, picture_file_name, calories, min_stock_amount FROM products WHERE id = %s', :product_id),
	$$VALUES ('Élodie''s chèvre'::text, 'chèvre & poivre'::text, 'Jo''s chèvre.png'::text, 4.5::double precision, 3::double precision)$$,
	'text is bound as supplied and omitted amounts survive');

SELECT is(to_jsonb(public.update_product_numbers(:product_id, '{"name":"occupied product name","tare_weight":"NaN","calories":"Infinity"}')),
	'{"ok":false,"code":"VQ003","context":{"column":"calories"},"payload":null}'::jsonb, 'the first finite check precedes a duplicate name');
SELECT throws_ok(format('SELECT public.update_product_numbers(%s, %L)', :product_id, '{"name":"occupied product name","calories":"2"}'),
	'23505', NULL, 'a duplicate name with finite numbers reaches the unique constraint');
SELECT throws_ok(format('SELECT public.update_product_numbers(%s, %L)', :product_id, '{"name":null,"calories":"Infinity"}'),
	'23502', NULL, 'a null name precedes a finite refusal');
SELECT throws_ok(format('SELECT public.update_product_numbers(%s, %L)', :product_id, '{"name":null,"calories":"Infinity","tare_weight":"heavy"}'),
	'22P02', NULL, 'malformed amounts precede the null name');
SELECT throws_ok(format('SELECT public.update_product_numbers(%s, %L)', :product_id, '{"description":{"value":"nested"},"calories":"5"}'),
	'22023', NULL, 'a text value must be scalar');
SELECT throws_ok(format('SELECT public.update_product_numbers(%s, %L)', :product_id, '{"description":"unsupported","active":1,"calories":"5"}'),
	'22023', NULL, 'mixed edits with any other column are outside this operation');
SELECT results_eq(format('SELECT name, description, picture_file_name, calories, tare_weight FROM products WHERE id = %s', :product_id),
	$$VALUES ('Élodie''s chèvre'::text, 'chèvre & poivre'::text, 'Jo''s chèvre.png'::text, 4.5::double precision, 3.25::double precision)$$,
	'refusals preserve both text and amounts');

SELECT is(to_jsonb(public.update_product_numbers(:product_id, '{"description":null,"picture_file_name":null,"tare_weight":0}')),
	'{"ok":true,"code":null,"context":{},"payload":true}'::jsonb, 'explicit null clears nullable text columns with a numeric edit');
SELECT results_eq(format('SELECT description, picture_file_name, calories, tare_weight FROM products WHERE id = %s', :product_id),
	$$VALUES (NULL::text, NULL::text, 4.5::double precision, 0::double precision)$$, 'omitted calories survive clearing the text');

SELECT * FROM finish();
ROLLBACK;
