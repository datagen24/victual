-- @runs-as: application
BEGIN;
SELECT plan(15);

SELECT ok(NOT prosecdef AND provolatile = 'v' AND NOT proretset
	AND prorettype = 'victual_auth.domain_result'::regtype, 'conversion deletion returns one invoker result')
FROM pg_proc WHERE oid = 'public.delete_quantity_unit_conversion(integer)'::regprocedure;
SELECT ok(bool_and(NOT prosecdef AND NOT has_function_privilege(:'second_login', oid, 'EXECUTE')),
	'an unrelated login cannot execute the operation or its invoker helpers')
FROM pg_proc WHERE oid IN ('public.delete_quantity_unit_conversion'::regproc,
	'public.conversion_range_refusal'::regproc, 'public.lock_conversion_delete_paths'::regproc);

INSERT INTO locations (name) VALUES ('conversion deletion shelf') RETURNING id AS shelf \gset
INSERT INTO quantity_units (id, name) VALUES
	(98401, 'global A'), (98402, 'global B'), (98403, 'global C'),
	(98404, 'unit {to_unit}'), (98405, 'unit B'), (98406, E'unit C\nline'),
	(98407, 'overflow A'), (98408, 'overflow B'), (98409, 'overflow C');
INSERT INTO products (id, name, location_id, qu_id_stock, qu_id_purchase, qu_id_consume, qu_id_price)
VALUES (-98401, 'deletion product', :shelf, 98406, 98406, 98406, 98406);

-- A cached identity at one endpoint does not protect the pair. Exercise the
-- direct trigger here. The HTTP race covers the operation before mutation.
SAVEPOINT identity_only;
INSERT INTO quantity_unit_conversions (from_qu_id, to_qu_id, factor)
VALUES (98406, 98405, 2) RETURNING id AS shortcut \gset
DELETE FROM cache__quantity_unit_conversions_resolved WHERE product_id = -98401 AND from_qu_id <> to_qu_id;
SELECT EXISTS (SELECT FROM cache__quantity_unit_conversions_resolved
	WHERE product_id = -98401 AND from_qu_id = 98406 AND to_qu_id = 98406) AS identity_remains \gset
DELETE FROM quantity_unit_conversions WHERE id = :shortcut;
SELECT EXISTS (SELECT FROM pg_locks WHERE pid = pg_backend_pid() AND granted
	AND relation = 'public.cache__quantity_unit_conversions_resolved'::regclass
	AND mode = 'ShareRowExclusiveLock') AS held \gset
ROLLBACK TO identity_only;
SELECT ok(:'identity_remains'::boolean AND :'held'::boolean, 'a global pair with only an endpoint identity requires the stronger lock');

-- Each direct edge hides the two-step path until that edge is removed.
INSERT INTO quantity_unit_conversions (from_qu_id, to_qu_id, factor, product_id) VALUES
	(98401, 98403, 1, NULL), (98402, 98403, power(2::float8, 511), NULL), (98401, 98402, power(2::float8, 512), NULL),
	(98404, 98406, 1, -98401), (98405, 98406, power(2::float8, 511), -98401), (98404, 98405, power(2::float8, 512), -98401),
	(98407, 98409, 1, NULL), (98408, 98409, power(2::float8, 512), NULL), (98407, 98408, power(2::float8, 512), NULL);

SELECT id AS global_id FROM quantity_unit_conversions WHERE from_qu_id = 98401 AND to_qu_id = 98403 \gset
SELECT id AS product_edge FROM quantity_unit_conversions WHERE from_qu_id = 98406 AND to_qu_id = 98404 \gset
SELECT id AS overflow_id FROM quantity_unit_conversions WHERE from_qu_id = 98407 AND to_qu_id = 98409 \gset
CREATE TEMP TABLE saved_edges AS TABLE quantity_unit_conversions;
CREATE TEMP TABLE saved_cache AS TABLE cache__quantity_unit_conversions_resolved;

SELECT results_eq(format('SELECT * FROM public.delete_quantity_unit_conversion(%s)', :global_id),
	$$VALUES (false, 'VQ952'::text, '{"from_unit":"global A","to_unit":"global C"}'::jsonb, NULL::jsonb)$$,
	'the global chain needs no product');
SELECT results_eq(format('SELECT * FROM public.delete_quantity_unit_conversion(%s)', :product_edge),
	$$VALUES (false, 'VQ953'::text, jsonb_build_object('from_unit', 'unit {to_unit}',
		'to_unit', '"unit C\nline"', 'product_id', -98401), NULL::jsonb)$$,
	'deleting the inverse returns both display names and a signed JSON integer');
SELECT results_eq(format('SELECT * FROM public.delete_quantity_unit_conversion(%s)', :overflow_id),
	$$VALUES (false, 'VQ955'::text, '{}'::jsonb, NULL::jsonb)$$,
	'arithmetic overflow has no named offender');
SELECT bag_eq('TABLE quantity_unit_conversions', 'TABLE saved_edges', 'all original pairs remain');
SELECT bag_eq('TABLE cache__quantity_unit_conversions_resolved', 'TABLE saved_cache', 'no cached path changed');
SELECT throws_ok(format('DELETE FROM quantity_unit_conversions WHERE id = %s', :product_edge),
	'VQ952', NULL, 'direct SQL retains the trigger backstop');
SELECT results_eq($$SELECT * FROM public.delete_quantity_unit_conversion(NULL)$$,
	$$VALUES (true, NULL::text, '{}'::jsonb, 'true'::jsonb)$$, 'a missing target is a successful no-op');

-- This setting rounds the lower normal boundary down on the cache text round trip.
SAVEPOINT rounded;
UPDATE quantity_unit_conversions SET factor = power(2::float8, 511) WHERE from_qu_id = 98404 AND to_qu_id = 98405;
SET LOCAL extra_float_digits = 0;
SELECT results_eq(format('SELECT * FROM public.delete_quantity_unit_conversion(%s)', :product_edge),
	$$VALUES (false, 'VQ953'::text, jsonb_build_object('from_unit', '"unit C\nline"',
		'to_unit', 'unit {to_unit}', 'product_id', -98401), NULL::jsonb)$$,
	'the projection validates the same rounded factor the cache would store');
ROLLBACK TO rounded;

UPDATE quantity_unit_conversions SET factor = 2 WHERE from_qu_id = 98404 AND to_qu_id = 98405;
SELECT results_eq(format('SELECT * FROM public.delete_quantity_unit_conversion(%s)', :product_edge),
	$$VALUES (true, NULL::text, '{}'::jsonb, 'true'::jsonb)$$, 'a valid replacement path permits deletion');
SELECT is_empty('SELECT id FROM quantity_unit_conversions WHERE from_qu_id IN (98404, 98406) AND to_qu_id IN (98404, 98406)',
	'both directions of the shortcut are gone');
SELECT results_eq('SELECT factor::float8 FROM cache__quantity_unit_conversions_resolved
	WHERE product_id = -98401 AND from_qu_id = 98404 AND to_qu_id = 98406',
	'SELECT power(2::float8, 512)', 'the cache uses the replacement path');
SELECT results_eq(format('SELECT * FROM public.delete_quantity_unit_conversion(%s)', :product_edge),
	$$VALUES (true, NULL::text, '{}'::jsonb, 'true'::jsonb)$$, 'a concurrent winner leaves a successful no-op');

SELECT * FROM finish();
ROLLBACK;
