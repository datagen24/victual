-- @runs-as: application
BEGIN;
SELECT plan(18);

SELECT ok(NOT prosecdef AND provolatile = 'v' AND NOT proisstrict AND NOT proretset
	AND prorettype = 'victual_auth.domain_result'::regtype,
	'the writer is a volatile invoker that accepts nulls')
FROM pg_proc WHERE oid = 'public.write_storage_class_temperatures'::regproc;
SELECT ok(NOT has_function_privilege(:'second_login', 'public.write_storage_class_temperatures'::regproc, 'EXECUTE'),
	'an unrelated login cannot call the writer');

CREATE FUNCTION pg_temp.temperatures(id integer, low numeric, high numeric, name text DEFAULT 'pgTAP temperature class',
	sort_order integer DEFAULT 0, active smallint DEFAULT 1, freezer smallint DEFAULT 0,
	fields text[] DEFAULT '{min_temp_c,max_temp_c,name,sort_order,active,treats_as_freezer}')
RETURNS jsonb LANGUAGE sql AS $$
	SELECT to_jsonb(public.write_storage_class_temperatures(id, low, high, name, sort_order, active, freezer,
		'min_temp_c' = ANY(fields), 'max_temp_c' = ANY(fields), 'name' = ANY(fields),
		'sort_order' = ANY(fields), 'active' = ANY(fields), 'treats_as_freezer' = ANY(fields)));
$$;

SELECT pg_temp.temperatures(NULL, NULL, 1e500, fields => '{name,max_temp_c}') AS inserted \gset
SELECT (:'inserted'::jsonb->>'payload')::integer AS id \gset
SELECT is(:'inserted'::jsonb, jsonb_build_object('ok',true,'code',NULL,'context','{}'::jsonb,'payload',:id),
	'the insert returns its integer id');
SELECT results_eq(format('SELECT min_temp_c, max_temp_c, sort_order, active, treats_as_freezer FROM storage_classes WHERE id = %s', :id),
	$$VALUES (NULL::numeric, 1e500, 0, 1::smallint, 0::smallint)$$,
	'the insert preserves numeric precision and table defaults');

SELECT is(pg_temp.temperatures(:id, -1e500, NULL, fields => '{min_temp_c,max_temp_c}'),
	'{"ok":true,"code":null,"context":{},"payload":true}'::jsonb, 'the update returns true');
SELECT results_eq(format('SELECT name, min_temp_c, max_temp_c FROM storage_classes WHERE id = %s', :id),
	$$VALUES ('pgTAP temperature class'::text, -1e500, NULL::numeric)$$,
	'the update clears an explicit null and preserves the omitted name');

SELECT is(pg_temp.temperatures(:id, 'NaN', NULL), '{"ok":false,"code":"VQ003","context":{"column":"min_temp_c"},"payload":null}'::jsonb,
	'a non-finite minimum returns its column');
SELECT is(pg_temp.temperatures(NULL, '-Infinity', 'Infinity'), '{"ok":false,"code":"VQ003","context":{"column":"max_temp_c"},"payload":null}'::jsonb,
	'the maximum wins over the minimum and the duplicate name');
SELECT throws_ok($$SELECT pg_temp.temperatures(NULL, NULL, NULL, fields => '{}')$$, '23502', NULL,
	'an insert with no supplied columns uses the table defaults and requires a name');
SELECT throws_ok($$SELECT pg_temp.temperatures(NULL, NULL, 'NaN', NULL)$$, '23502', NULL,
	'a null name reaches the earlier native refusal');
SELECT throws_ok($$SELECT pg_temp.temperatures(NULL, NULL, 'NaN', sort_order => NULL)$$, '23502', NULL,
	'a null sort order reaches the earlier native refusal');
SELECT throws_ok($$SELECT pg_temp.temperatures(NULL, NULL, 'NaN', active => 2::smallint)$$, '23514', NULL,
	'an invalid active flag reaches the earlier native refusal');
SELECT throws_ok($$SELECT pg_temp.temperatures(NULL, NULL, 'NaN', freezer => NULL)$$, '23502', NULL,
	'a null freezer flag reaches the earlier native refusal');
SELECT is(pg_temp.temperatures(NULL, NULL, 'NaN', freezer => 2::smallint),
	'{"ok":false,"code":"VQ003","context":{"column":"max_temp_c"},"payload":null}'::jsonb,
	'the temperature refusal precedes the freezer flag check');
SELECT throws_ok($$SELECT pg_temp.temperatures(NULL, 'cold', 'NaN')$$, '22P02', NULL,
	'malformed input fails its cast before the finite check');
SELECT throws_ok($$SELECT pg_temp.temperatures(NULL, 2, 4)$$, '23505', NULL,
	'a duplicate name alone retains the native unique refusal');

SELECT is(pg_temp.temperatures(-98777, NULL, 'NaN'), '{"ok":true,"code":null,"context":{},"payload":true}'::jsonb,
	'an update whose target disappeared affects zero rows');
SELECT results_eq(format('SELECT name, min_temp_c, max_temp_c FROM storage_classes WHERE id = %s', :id),
	$$VALUES ('pgTAP temperature class'::text, -1e500, NULL::numeric)$$, 'refusals left the stored values intact');

SELECT * FROM finish();
ROLLBACK;
