-- @runs-as: application
BEGIN;
SELECT plan(33);

SELECT ok(NOT prosecdef AND provolatile = 'v' AND NOT proretset
	AND prorettype = 'victual_auth.domain_result'::regtype
	AND NOT has_function_privilege(:'second_login', oid, 'EXECUTE'),
	'the application calls a volatile invoker returning one domain result, closed to an unrelated login')
FROM pg_proc WHERE oid = 'public.apply_barcode_conversion_defaults(integer,double precision)'::regprocedure;

INSERT INTO locations (id, name) VALUES (99860, 'Barcode defaults shelf');
INSERT INTO quantity_units (id, name) VALUES (99860, 'Defaults X'), (99861, 'Defaults purchase'),
	(99862, 'Defaults stock'), (99863, 'Defaults consume'), (99864, 'Defaults price'),
	(99865, 'Defaults Y'), (99866, 'Defaults Z');
CREATE FUNCTION pg_temp.add_product(purchase integer, consume integer, price integer)
RETURNS integer LANGUAGE sql AS $$
	INSERT INTO products (name, location_id, qu_id_purchase, qu_id_stock, qu_id_consume, qu_id_price)
	VALUES ('Barcode defaults product', 99860, purchase, 99862, consume, price) RETURNING id
$$;
SELECT pg_get_serial_sequence('public.quantity_unit_conversions', 'id') AS conv_seq,
	pg_get_serial_sequence('public.cache__quantity_unit_conversions_resolved', 'id') AS cache_seq \gset

-- Count the ordinary writes on the same graph, including the final cache rebuild.
SAVEPOINT normal;
SELECT nextval(:'cache_seq') AS cache_start \gset
SELECT pg_temp.add_product(99861, 99863, 99864) AS product \gset
SELECT currval(:'cache_seq') - :cache_start AS ordinary_cache_writes \gset
ROLLBACK TO normal;

SET CONSTRAINTS products_default_qu_conversions_deferred, products_ins_deferred DEFERRED;
SET LOCAL victual.barcode_product_name = 'Barcode defaults product';
SELECT nextval(:'cache_seq') AS cache_start \gset
SELECT pg_temp.add_product(99861, 99863, 99864) AS product \gset
SET LOCAL victual.barcode_product_name = '';
SELECT is(to_jsonb(public.apply_barcode_conversion_defaults(:product, 7)),
	'{"ok":true,"code":null,"context":{},"payload":true}'::jsonb, 'ordinary defaults return success');
SELECT results_eq(format('SELECT from_qu_id, to_qu_id, factor FROM quantity_unit_conversions WHERE product_id = %s ORDER BY id', :product),
	'VALUES (99861,99862,1::float8),(99862,99861,1::float8),(99863,99862,1::float8),
		(99862,99863,1::float8),(99864,99862,1::float8),(99862,99864,1::float8)',
	'the purchase, consumption and price pairs use 1 in order when the ordinary defaults fit');
SET CONSTRAINTS products_default_qu_conversions_deferred, products_ins_deferred IMMEDIATE;
SELECT is(currval(:'cache_seq') - :cache_start, :ordinary_cache_writes::bigint,
	'the explicit defaults and final rebuild consume the ordinary cache identities');
ROLLBACK TO normal;

-- A 1:1 purchase pair would join global paths into X -> Y at 2^1023.
SAVEPOINT purchase_chain;
INSERT INTO products (name, location_id, qu_id_purchase, qu_id_stock)
VALUES ('Barcode defaults X stock', 99860, 99860, 99860) RETURNING id AS x_product \gset
INSERT INTO products (name, location_id, qu_id_purchase, qu_id_stock)
VALUES ('Barcode defaults Z stock', 99860, 99866, 99866) RETURNING id AS z_product \gset
INSERT INTO quantity_unit_conversions (from_qu_id, to_qu_id, factor)
VALUES (99860, 99861, power(2::float8,511)), (99862, 99865, power(2::float8,512));
SET CONSTRAINTS products_default_qu_conversions_deferred, products_ins_deferred DEFERRED;
SET LOCAL victual.barcode_product_name = 'Barcode defaults product';
SAVEPOINT offered;
SELECT pg_temp.add_product(99861, 99862, 99862) AS product \gset
SET LOCAL victual.barcode_product_name = '';
SELECT ok(ok, 'the offered factor permits the purchase pair') FROM public.apply_barcode_conversion_defaults(:product, 0.5);
SELECT is((SELECT factor FROM quantity_unit_conversions
	WHERE product_id = :product AND from_qu_id = 99861 AND to_qu_id = 99862), 0.5::float8,
	'the purchase pair already has the offered factor before either queued trigger runs');
SET CONSTRAINTS products_default_qu_conversions_deferred, products_ins_deferred IMMEDIATE;
SELECT is((SELECT factor::float8 FROM cache__quantity_unit_conversions_resolved
	WHERE product_id = :product AND from_qu_id = 99860 AND to_qu_id = 99865),
	power(2::float8,1022), 'the rebuilt cache contains the inclusive boundary');
ROLLBACK TO offered;

-- The offer would rescue purchase, but price would still fail. Preserve the purchase refusal.
INSERT INTO quantity_unit_conversions (from_qu_id, to_qu_id, factor) VALUES (99864,99866,power(2::float8,-513));
SELECT pg_temp.add_product(99861, 99863, 99864) AS product \gset
SET LOCAL victual.barcode_product_name = '';
SELECT currval(:'cache_seq') AS cache_start \gset
SELECT throws_ok('SET CONSTRAINTS products_default_qu_conversions_deferred, products_ins_deferred IMMEDIATE',
	'VQ952', NULL, 'the queued purchase check exhausts cache identities before the named refusal');
SELECT currval(:'cache_seq') - :cache_start AS named_cache_writes \gset
SELECT currval(:'cache_seq') AS cache_start \gset
SELECT currval(:'conv_seq') AS before_refusal \gset
SELECT is(to_jsonb(public.apply_barcode_conversion_defaults(:product, 0.5)),
	jsonb_build_object('ok', false, 'code', 'VQ953', 'payload', NULL,
		'context', jsonb_build_object('from_unit','Defaults X','to_unit','Defaults Y','product_id',:product)),
	'two failing projections return the first ordinary refusal with both unit names and the inserted product id');
SELECT is(currval(:'conv_seq') - :before_refusal, 2::bigint, 'only the refused purchase pair reserves conversion ids');
SELECT is(currval(:'cache_seq') - :cache_start, :named_cache_writes::bigint,
	'the refused purchase pair reserves every cache id the ordinary refresh would use');
SELECT is_empty(format('SELECT id FROM quantity_unit_conversions WHERE product_id = %s', :product),
	'the refused purchase pair has no stored direction');

-- A restore can leave the next cache id in use. The refresh deletes rows whose paths
-- contain purchase or stock, so only an occupied id outside those paths takes precedence.
SAVEPOINT cache_collision;
UPDATE cache__quantity_unit_conversions_resolved SET id = currval(:'cache_seq') + 2
WHERE product_id = :z_product AND from_qu_id = 99866 AND to_qu_id = 99866 RETURNING id AS occupied \gset
SELECT throws_ok(format('SELECT public.apply_barcode_conversion_defaults(%s, 0.5)', :product),
	'23505', NULL, 'an unaffected cache row already owns the second id and wins over the named refusal');
SELECT is(currval(:'cache_seq'), :occupied::bigint, 'the cache identity stops at the conflicting row');
ROLLBACK TO cache_collision;
UPDATE cache__quantity_unit_conversions_resolved SET id = currval(:'cache_seq') + 2
WHERE product_id = :x_product AND from_qu_id = 99860 AND to_qu_id = 99861 RETURNING id AS affected \gset
SELECT is((SELECT code FROM public.apply_barcode_conversion_defaults(:product, 0.5)), 'VQ953',
	'a cache id held by a path the refresh would replace permits the named refusal');
SELECT is((SELECT from_qu_id FROM cache__quantity_unit_conversions_resolved WHERE id = :affected), 99860,
	'the structured refusal leaves that cached path intact');
ROLLBACK TO purchase_chain;

SAVEPOINT arithmetic;
INSERT INTO quantity_unit_conversions (from_qu_id, to_qu_id, factor)
VALUES (99860,99861,power(2::float8,600)), (99862,99865,power(2::float8,600));
SET CONSTRAINTS products_default_qu_conversions_deferred, products_ins_deferred DEFERRED;
SET LOCAL victual.barcode_product_name = 'Barcode defaults product';
SELECT pg_temp.add_product(99861, 99862, 99862) AS product \gset
SET LOCAL victual.barcode_product_name = '';
SELECT currval(:'cache_seq') AS cache_start \gset
SELECT throws_ok('SET CONSTRAINTS products_default_qu_conversions_deferred, products_ins_deferred IMMEDIATE',
	'VQ952', NULL, 'the ordinary refresh fails while calculating the projected factors');
SELECT currval(:'cache_seq') - :cache_start AS arithmetic_cache_writes \gset
SELECT currval(:'cache_seq') AS cache_start, currval(:'conv_seq') AS conv_start \gset
SELECT is(to_jsonb(public.apply_barcode_conversion_defaults(:product, 1)),
	'{"ok":false,"code":"VQ955","context":{},"payload":null}'::jsonb, 'arithmetic overflow returns the unnamed chain refusal');
SELECT ok(currval(:'conv_seq') - :conv_start = 2 AND currval(:'cache_seq') - :cache_start = :arithmetic_cache_writes,
	'the overflowing purchase pair consumes both conversion ids and the ordinary arithmetic failure cache ids');
ROLLBACK TO arithmetic;

-- The largest finite double rounds above the limit at this display precision.
-- The multiplication succeeds. Only reading the inserted cache text fails.
SAVEPOINT arithmetic;
INSERT INTO quantity_unit_conversions (from_qu_id, to_qu_id, factor)
VALUES (99860,99861,power(2::float8,511)), (99862,99865,power(2::float8,513) - power(2::float8,460));
SET LOCAL extra_float_digits = 0;
SET CONSTRAINTS products_default_qu_conversions_deferred, products_ins_deferred DEFERRED;
SET LOCAL victual.barcode_product_name = 'Barcode defaults product';
SELECT pg_temp.add_product(99861, 99862, 99862) AS product \gset
SET LOCAL victual.barcode_product_name = '';
SELECT currval(:'cache_seq') AS cache_start \gset
SELECT throws_ok('SET CONSTRAINTS products_default_qu_conversions_deferred, products_ins_deferred IMMEDIATE',
	'VQ952', NULL, 'the ordinary refresh fails when reading back the rounded cache factor');
SELECT currval(:'cache_seq') - :cache_start AS arithmetic_cache_writes \gset
SELECT cmp_ok(:arithmetic_cache_writes::bigint, '>', 0::bigint, 'the ordinary refresh allocated ids before reading the cache');
SELECT currval(:'cache_seq') AS cache_start, currval(:'conv_seq') AS conv_start \gset
SELECT is(to_jsonb(public.apply_barcode_conversion_defaults(:product, 1)),
	'{"ok":false,"code":"VQ955","context":{},"payload":null}'::jsonb, 'text round-trip overflow returns the unnamed chain refusal');
SELECT ok(currval(:'conv_seq') - :conv_start = 2 AND currval(:'cache_seq') - :cache_start = :arithmetic_cache_writes,
	'text round-trip overflow reserves all the ordinary conversion and cache ids');
ROLLBACK TO arithmetic;

SAVEPOINT global_override;
INSERT INTO quantity_unit_conversions (from_qu_id, to_qu_id, factor)
VALUES (99861,99862,power(2::float8,511)), (99863,99865,power(2::float8,512));
SET CONSTRAINTS products_default_qu_conversions_deferred, products_ins_deferred DEFERRED;
SET LOCAL victual.barcode_product_name = 'Barcode defaults product';
SELECT pg_temp.add_product(99861, 99863, 99862) AS product \gset
SET LOCAL victual.barcode_product_name = '';
SAVEPOINT missing_pair;
SELECT ok(ok, 'a product override can make the consumption default fit')
FROM public.apply_barcode_conversion_defaults(:product, 0.5);
SELECT results_eq(format('SELECT from_qu_id, to_qu_id, factor FROM quantity_unit_conversions WHERE product_id = %s ORDER BY id', :product),
	'VALUES (99861,99862,0.5::float8),(99862,99861,2::float8),(99863,99862,1::float8),(99862,99863,1::float8)',
	'the override and its inverse precede the consumption pair');
SELECT is((SELECT factor FROM quantity_unit_conversions WHERE product_id IS NULL AND from_qu_id = 99861 AND to_qu_id = 99862),
	power(2::float8,511), 'the overridden global conversion retains its factor');
ROLLBACK TO missing_pair;

-- A caller can supply an existing product-specific purchase pair before applying defaults.
INSERT INTO quantity_unit_conversions (from_qu_id, to_qu_id, factor, product_id)
VALUES (99861,99862,power(2::float8,511),:product);
SELECT is((SELECT code FROM public.apply_barcode_conversion_defaults(:product, 0.5)), 'VQ953',
	'the existing purchase factor governs the consumption refusal');
SELECT is((SELECT factor FROM quantity_unit_conversions WHERE product_id = :product AND from_qu_id = 99861 AND to_qu_id = 99862),
	power(2::float8,511), 'a caller cannot replace a stored product-specific factor with its offer');
ROLLBACK TO global_override;

-- Purchase equals stock. Consumption succeeds before the price pair connects X to Y.
INSERT INTO quantity_unit_conversions (from_qu_id, to_qu_id, factor)
VALUES (99860,99862,power(2::float8,511)), (99864,99865,power(2::float8,512));
SELECT nextval(:'cache_seq') AS cache_start \gset
SELECT throws_ok('SELECT pg_temp.add_product(99862, 99863, 99864)', 'VQ952', NULL,
	'the ordinary product trigger reaches its price backstop on this graph');
SELECT currval(:'cache_seq') - :cache_start AS ordinary_refusal_writes \gset
SAVEPOINT lookup;
SET CONSTRAINTS products_default_qu_conversions_deferred, products_ins_deferred DEFERRED;
SET LOCAL victual.barcode_product_name = 'Barcode defaults product';
SELECT pg_temp.add_product(99862, 99863, 99864) AS product \gset
SET LOCAL victual.barcode_product_name = '';
SELECT currval(:'cache_seq') AS cache_start, currval(:'conv_seq') AS conv_start \gset
SELECT to_jsonb(public.apply_barcode_conversion_defaults(:product, 1)) AS refusal \gset
SELECT is(:'refusal'::jsonb, jsonb_build_object('ok', false, 'code', 'VQ953', 'payload', NULL, 'context',
		jsonb_build_object('from_unit','Defaults X','to_unit','Defaults Y','product_id',:product)),
	'the price refusal identifies both units and the stored product');
SELECT ok(currval(:'conv_seq') - :conv_start = 4 AND currval(:'cache_seq') - :cache_start = :ordinary_refusal_writes,
	'the accepted consumption pair and refused price pair consume the ordinary conversion and cache ids');
SELECT results_eq(format('SELECT from_qu_id,to_qu_id FROM quantity_unit_conversions WHERE product_id = %s ORDER BY id', :product),
	'VALUES (99863,99862),(99862,99863)', 'both directions of the earlier consumption pair wait for host rollback');
ROLLBACK TO lookup;
SELECT ok(NOT EXISTS (SELECT FROM products WHERE id = :product)
	AND NOT EXISTS (SELECT FROM quantity_unit_conversions WHERE product_id = :product)
	AND NOT EXISTS (SELECT FROM cache__quantity_unit_conversions_resolved WHERE product_id = :product),
	'host rollback removes the claimed product, the earlier pair and its cached paths');

SELECT * FROM finish();
ROLLBACK;
