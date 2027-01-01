-- @runs-as: application
BEGIN;
SELECT plan(24);

SELECT ok(NOT prosecdef AND provolatile = 'v' AND NOT proisstrict AND NOT proretset
	AND prorettype = 'victual_auth.domain_result'::regtype, 'conversion creation returns one invoker result')
FROM pg_proc WHERE oid = 'public.create_quantity_unit_conversion(integer,integer,double precision,integer)'::regprocedure;
SELECT ok(NOT prosecdef AND provolatile = 'v'
	AND NOT has_function_privilege(:'second_login', oid, 'EXECUTE'),
	'only authorized callers can take conversion insert locks through the volatile invoker')
FROM pg_proc WHERE oid = 'public.lock_conversion_insert_paths(integer,integer)'::regprocedure;
SELECT ok(NOT has_function_privilege(:'second_login', 'public.create_quantity_unit_conversion'::regproc, 'EXECUTE')
	AND NOT has_function_privilege(:'second_login', 'public.assert_conversion_insert_unique'::regproc, 'EXECUTE'),
	'an unrelated login cannot execute the conversion operations');

INSERT INTO locations (name) VALUES ('conversion creation shelf') RETURNING id AS location_id \gset
INSERT INTO quantity_units (name) VALUES ('conversion creation source') RETURNING id AS source_id \gset
INSERT INTO quantity_units (name) VALUES ('conversion creation target') RETURNING id AS target_id \gset
INSERT INTO quantity_units (name) VALUES ('conversion creation third unit') RETURNING id AS third_id \gset
INSERT INTO quantity_units (name) VALUES ('conversion creation fourth unit') RETURNING id AS fourth_id \gset
INSERT INTO products (name, location_id, qu_id_purchase, qu_id_stock, qu_id_consume, qu_id_price)
VALUES ('conversion creation product', :location_id, :target_id, :target_id, :target_id, :target_id) RETURNING id AS product_id \gset

SELECT to_jsonb(public.create_quantity_unit_conversion(:source_id, :target_id, 4, NULL)) AS created \gset
SELECT is(:'created'::jsonb, jsonb_build_object('ok', true, 'code', NULL, 'context', '{}'::jsonb, 'payload',
	(SELECT id FROM quantity_unit_conversions WHERE from_qu_id = :source_id AND to_qu_id = :target_id AND product_id IS NULL)),
	'creation returns the submitted row id');
SELECT results_eq(format('SELECT from_qu_id, to_qu_id, factor FROM quantity_unit_conversions
	WHERE from_qu_id IN (%s, %s) AND product_id IS NULL ORDER BY id', :source_id, :target_id),
	format('VALUES (%s, %s, 4::double precision), (%s, %s, 0.25::double precision)', :source_id, :target_id, :target_id, :source_id),
	'the trigger inserts the inverse after the submitted conversion');
SELECT results_eq(format('SELECT from_qu_id, to_qu_id, factor::double precision FROM cache__quantity_unit_conversions_resolved
	WHERE product_id = %s AND from_qu_id <> to_qu_id ORDER BY from_qu_id', :product_id),
	format('VALUES (%s, %s, 4::double precision), (%s, %s, 0.25::double precision)', :source_id, :target_id, :target_id, :source_id),
	'the product cache contains both directions');

-- A BY DEFAULT identity permits explicit ids. The inverse consumes the next
-- sequence value, so the following generated id collides with the explicit one.
SELECT pg_get_serial_sequence('public.quantity_unit_conversions', 'id') AS conversion_seq \gset
INSERT INTO quantity_unit_conversions (id, from_qu_id, to_qu_id, factor, product_id)
VALUES (currval(:'conversion_seq') + 2, :third_id, :fourth_id, 2, :product_id) RETURNING id AS collision_id \gset

CREATE TEMP VIEW conversion_create_state AS SELECT jsonb_build_object(
	'conversions', (SELECT jsonb_agg(to_jsonb(c) ORDER BY id) FROM quantity_unit_conversions c),
	'cache', (SELECT jsonb_agg(to_jsonb(c) ORDER BY id) FROM cache__quantity_unit_conversions_resolved c)
) AS state;
SELECT state AS before_refusals FROM conversion_create_state \gset
SELECT throws_ok(format('SELECT public.create_quantity_unit_conversion(%s, %s, %L, NULL)', :source_id, :third_id, '1e308'),
	'23505', NULL, 'a generated id collision precedes the own-factor refusal');
SELECT is(currval(:'conversion_seq'), :collision_id::bigint, 'the collision consumes only its candidate id');
SELECT results_eq(format('SELECT * FROM public.create_quantity_unit_conversion(%s, %s, %L, NULL)', :source_id, :third_id, '2.225073858507201e-308'),
	$$VALUES (false, 'VQ954'::text, '{}'::jsonb, NULL::jsonb)$$, 'a subnormal factor returns VQ954 with empty context and SQL NULL payload');
SELECT is(currval(:'conversion_seq'), :collision_id::bigint + 1, 'the own-factor refusal consumes one candidate id');
SELECT results_eq(format('SELECT * FROM public.create_quantity_unit_conversion(%s, %s, %L, %s)', :source_id, :third_id, '1e308', :product_id),
	$$VALUES (false, 'VQ954'::text, '{}'::jsonb, NULL::jsonb)$$, 'a product-specific factor with a subnormal inverse returns VQ954');

SELECT throws_ok(format('SELECT public.create_quantity_unit_conversion(%s, %s, %L, 0)', :source_id, :target_id, '1e308'),
	'P0001', 'QU conversion already exists', 'product zero duplicates a global conversion before the range check');
SELECT throws_ok(format('INSERT INTO quantity_unit_conversions (from_qu_id, to_qu_id, factor, product_id)
	VALUES (%s, %s, %L, %s)', :third_id, :fourth_id, '1e308', :product_id),
	'P0001', 'QU conversion already exists', 'a direct insert retains the duplicate trigger and its precedence');
SELECT throws_ok(format('SELECT public.create_quantity_unit_conversion(NULL, %s, %L, NULL)', :target_id, '1e308'),
	'23502', NULL, 'a null source fails before the range check');
SELECT throws_ok(format('SELECT public.create_quantity_unit_conversion(%s, NULL, %L, NULL)', :source_id, '1e308'),
	'23502', NULL, 'a null target fails before the range check');
SELECT throws_ok(format('SELECT public.create_quantity_unit_conversion(%s, %s, NULL, NULL)', :source_id, :third_id),
	'23502', NULL, 'a null factor reaches NOT NULL');
SELECT throws_ok(format('SELECT public.create_quantity_unit_conversion(%s, %s, 0, NULL)', :source_id, :third_id),
	'23514', NULL, 'zero reaches the positive factor check');
SELECT throws_ok(format('SELECT public.create_quantity_unit_conversion(%s, %s, -1, NULL)', :source_id, :third_id),
	'23514', NULL, 'a negative factor reaches the positive factor check');
SELECT throws_ok(format('SELECT public.create_quantity_unit_conversion(%s, %s, %L, NULL)', :source_id, :third_id, 'NaN'),
	'23514', NULL, 'NaN reaches the positive finite factor check');
SELECT throws_ok(format('SELECT public.create_quantity_unit_conversion(%s, %s, %L, NULL)', :source_id, :third_id, 'Infinity'),
	'23514', NULL, 'infinity reaches the positive finite factor check');
SELECT throws_ok(format('SELECT public.create_quantity_unit_conversion(%s, %s, %L, NULL)', :source_id, :third_id, 'heavy'),
	'22P02', NULL, 'malformed text fails the cast');
SELECT throws_ok(format('INSERT INTO quantity_unit_conversions (from_qu_id, to_qu_id, factor) VALUES (%s, %s, %L)',
	:source_id, :third_id, '1e308'), 'VQ952', NULL, 'a direct insert retains the native own-factor backstop');
SELECT throws_ok(format('SELECT public.create_quantity_unit_conversion(%s, %s, %L, NULL)', :target_id, :third_id, '4e307'),
	'VQ952', NULL, 'an in-range factor in an out-of-range chain retains its native refusal');
SELECT is(state, :'before_refusals'::jsonb, 'all conversion and cache rows survive the refusals unchanged') FROM conversion_create_state;

SELECT * FROM finish();
ROLLBACK;
