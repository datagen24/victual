-- @runs-as: application
BEGIN;
SELECT plan(32);

SELECT ok(NOT prosecdef AND provolatile = 'v' AND NOT proisstrict AND NOT proretset
	AND prorettype = 'victual_auth.domain_result'::regtype, 'factor edits return the domain result as an invoker')
FROM pg_proc WHERE oid = 'public.update_conversion_factor(integer,double precision)'::regprocedure;
SELECT ok(NOT prosecdef AND provolatile = 'v' AND NOT proisstrict AND NOT proretset
	AND prorettype = 'victual_auth.domain_result'::regtype, 'mixed edits return the domain result as an invoker')
FROM pg_proc WHERE oid = 'public.update_conversion_fields(integer,jsonb)'::regprocedure;
SELECT ok(NOT has_function_privilege(:'second_login', 'public.update_conversion_factor'::regproc, 'EXECUTE')
	AND NOT has_function_privilege(:'second_login', 'public.update_conversion_fields'::regproc, 'EXECUTE')
	AND NOT has_function_privilege(:'second_login', 'public.assert_conversion_update_unique'::regproc, 'EXECUTE'),
	'an unrelated login cannot execute the conversion operations');

INSERT INTO locations (name) VALUES ('factor edit location') RETURNING id AS location_id \gset
INSERT INTO quantity_units (name) VALUES ('factor edit source') RETURNING id AS source_id \gset
INSERT INTO quantity_units (name) VALUES ('factor edit target') RETURNING id AS target_id \gset
INSERT INTO products (name, location_id, qu_id_purchase, qu_id_stock, qu_id_consume, qu_id_price)
VALUES ('factor edit product', :location_id, :target_id, :target_id, :target_id, :target_id) RETURNING id AS product_id \gset
INSERT INTO quantity_unit_conversions (from_qu_id, to_qu_id, factor)
VALUES (:source_id, :target_id, 2) RETURNING id AS conversion_id \gset

SELECT is(to_jsonb(public.update_conversion_factor(:conversion_id, 4)),
	'{"ok":true,"code":null,"context":{},"payload":true}'::jsonb, 'the edit succeeds');
SELECT results_eq(format('SELECT from_qu_id, to_qu_id, factor FROM quantity_unit_conversions
	WHERE from_qu_id IN (%s, %s) AND product_id IS NULL ORDER BY id', :source_id, :target_id),
	format('VALUES (%s, %s, 4::double precision), (%s, %s, 0.25::double precision)', :source_id, :target_id, :target_id, :source_id),
	'the edit writes the factor and its inverse');
SELECT results_eq(format('SELECT from_qu_id, to_qu_id, factor::double precision FROM cache__quantity_unit_conversions_resolved
	WHERE product_id = %s AND from_qu_id <> to_qu_id ORDER BY from_qu_id', :product_id),
	format('VALUES (%s, %s, 4::double precision), (%s, %s, 0.25::double precision)', :source_id, :target_id, :target_id, :source_id),
	'the product cache contains both directions');

CREATE TEMP VIEW conversion_state AS SELECT jsonb_build_object(
	'conversions', (SELECT jsonb_agg(to_jsonb(c) ORDER BY id) FROM quantity_unit_conversions c WHERE from_qu_id IN (:source_id, :target_id)),
	'cache', (SELECT jsonb_agg(to_jsonb(c) ORDER BY id) FROM cache__quantity_unit_conversions_resolved c WHERE from_qu_id IN (:source_id, :target_id))
) AS state;
SELECT state AS before_refusals FROM conversion_state \gset

SELECT results_eq(format('SELECT * FROM public.update_conversion_factor(%s, %L)', :conversion_id, '2.225073858507201e-308'),
	$$VALUES (false, 'VQ954'::text, '{}'::jsonb, NULL::jsonb)$$, 'a subnormal factor returns VQ954 with empty context and SQL NULL payload');
SELECT results_eq(format('SELECT * FROM public.update_conversion_factor(%s, %L)', :conversion_id, '1e308'),
	$$VALUES (false, 'VQ954'::text, '{}'::jsonb, NULL::jsonb)$$, 'a subnormal inverse gives the same refusal');
SELECT throws_ok(format('SELECT public.update_conversion_factor(%s, NULL)', :conversion_id),
	'23502', NULL, 'a null factor reaches NOT NULL');
SELECT throws_ok(format('SELECT public.update_conversion_factor(%s, 0)', :conversion_id),
	'23514', NULL, 'zero reaches the positive factor check');
SELECT throws_ok(format('SELECT public.update_conversion_factor(%s, -1)', :conversion_id),
	'23514', NULL, 'a negative factor reaches the positive factor check');
SELECT throws_ok(format('SELECT public.update_conversion_factor(%s, %L)', :conversion_id, 'Infinity'),
	'23514', NULL, 'infinity reaches the positive finite factor check');
SELECT throws_ok(format('SELECT public.update_conversion_factor(%s, %L)', :conversion_id, 'heavy'),
	'22P02', NULL, 'malformed text still fails the cast');
SELECT is(to_jsonb(public.update_conversion_factor(-1234567, '1e308')),
	'{"ok":true,"code":null,"context":{},"payload":true}'::jsonb, 'an out-of-range edit to a missing row succeeds');
SELECT throws_ok(format('UPDATE quantity_unit_conversions SET factor = %L WHERE id = %s', '1e308', :conversion_id),
	'VQ952', NULL, 'a direct edit retains the native range backstop');
SELECT throws_ok(format('SELECT public.assert_conversion_update_unique(%s, %s, %s, 0)', -1, :source_id, :target_id),
	'P0001', 'QU conversion already exists', 'product zero conflicts with the existing global conversion');
SELECT throws_ok(format('UPDATE quantity_unit_conversions SET from_qu_id = %s, to_qu_id = %s, factor = %L
	WHERE from_qu_id = %s AND to_qu_id = %s', :source_id, :target_id, '1e308', :target_id, :source_id),
	'P0001', 'QU conversion already exists', 'the update trigger refuses the duplicate first');
SELECT is(state, :'before_refusals'::jsonb, 'all conversion and cache rows survive the refusals unchanged') FROM conversion_state;

SELECT throws_ok(format('SELECT public.update_conversion_fields(%s, NULL)', :conversion_id),
	'22023', NULL, 'mixed edits require an object');
SELECT throws_ok(format('SELECT public.update_conversion_fields(%s, %L)', :conversion_id, '{"to_qu_id":1}'),
	'22023', NULL, 'mixed edits require a factor');
SELECT throws_ok(format('SELECT public.update_conversion_fields(%s, %L)', :conversion_id, '{"id":1,"factor":4}'),
	'22023', NULL, 'mixed edits refuse fields outside the write contract');
SELECT throws_ok(format('SELECT public.update_conversion_fields(%s, %L)', :conversion_id, '{"product_id":[],"factor":"1e308"}'),
	'22023', NULL, 'mixed edits require scalar fields');
SELECT throws_ok(format('SELECT public.update_conversion_fields(%s, %L)', :conversion_id, '{"from_qu_id":"heavy","factor":"1e308"}'),
	'22P02', NULL, 'the supplied unit must cast before checking the factor range');
SELECT throws_ok(format('SELECT public.update_conversion_fields(%s, %L)', :conversion_id, '{"to_qu_id":null,"factor":"1e308"}'),
	'23502', NULL, 'a null target reaches NOT NULL before the range refusal');
SELECT throws_ok(format('SELECT public.update_conversion_fields(%s, %L)', :conversion_id,
	jsonb_build_object('from_qu_id', :target_id, 'to_qu_id', :source_id, 'factor', '1e308')),
	'P0001', 'QU conversion already exists', 'the submitted pair is checked for a duplicate before the range refusal');
SELECT results_eq(format('SELECT * FROM public.update_conversion_fields(%s, %L)', :conversion_id,
	jsonb_build_object('product_id', :product_id, 'factor', '1e308')),
	$$VALUES (false, 'VQ954'::text, '{}'::jsonb, NULL::jsonb)$$, 'a mixed edit returns the direct range refusal');
SELECT is(to_jsonb(public.update_conversion_fields(-1234567, '{"from_qu_id":1,"factor":"1e308"}')),
	'{"ok":true,"code":null,"context":{},"payload":true}'::jsonb, 'a mixed edit of a missing row succeeds');
SELECT is(state, :'before_refusals'::jsonb, 'mixed refusals leave conversions and cache entries unchanged') FROM conversion_state;

SELECT is(to_jsonb(public.update_conversion_fields(:conversion_id, jsonb_build_object('product_id', :product_id, 'factor', 8))),
	'{"ok":true,"code":null,"context":{},"payload":true}'::jsonb, 'a mixed edit sets the product');
SELECT results_eq(format('SELECT from_qu_id, to_qu_id, factor FROM quantity_unit_conversions WHERE product_id = %s ORDER BY id', :product_id),
	format('VALUES (%s, %s, 8::double precision), (%s, %s, 0.125::double precision)', :source_id, :target_id, :target_id, :source_id),
	'both directions move to the supplied product with their new factors');
SELECT is(to_jsonb(public.update_conversion_fields(:conversion_id, '{"product_id":null,"factor":2}')),
	'{"ok":true,"code":null,"context":{},"payload":true}'::jsonb, 'an explicit null clears the product');
SELECT results_eq(format('SELECT from_qu_id, to_qu_id, factor FROM quantity_unit_conversions
	WHERE from_qu_id IN (%s, %s) AND product_id IS NULL ORDER BY id', :source_id, :target_id),
	format('VALUES (%s, %s, 2::double precision), (%s, %s, 0.5::double precision)', :source_id, :target_id, :target_id, :source_id),
	'both directions return to the global conversions');

SELECT * FROM finish();
ROLLBACK;
