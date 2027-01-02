-- ADR-0071: a publisher may remove an opt-in flag only while its product is missing or inactive.
BEGIN;
SELECT plan(13);

SELECT role_name AS publisher FROM victual_auth.role_binding WHERE purpose = 'mqtt_publisher' \gset
SELECT role_name AS catalog_owner FROM victual_auth.role_binding WHERE purpose = 'catalog_owner' \gset

SELECT ok(EXISTS (
	SELECT FROM pg_proc WHERE oid = to_regprocedure('public.mqtt_cleanup_orphaned_flag(integer)')
		AND proowner = :'catalog_owner'::regrole AND prosecdef AND prorettype = 'void'::regtype
		AND 'search_path=pg_catalog, pg_temp' = ANY(proconfig)
), 'The catalog owner runs cleanup with the fixed search path');
SELECT set_eq($$
	SELECT a.grantee::regrole::text, a.privilege_type, a.is_grantable
	FROM pg_proc p, aclexplode(coalesce(p.proacl, acldefault('f', p.proowner))) a
	WHERE p.oid = to_regprocedure('public.mqtt_cleanup_orphaned_flag(integer)') AND a.grantee <> p.proowner
$$, format('VALUES (%L::text, %L::text, false)', :'publisher'::regrole::text, 'EXECUTE'),
	'The publisher alone receives EXECUTE and cannot grant it to another role');

INSERT INTO products (id, name, location_id, qu_id_stock, qu_id_purchase, active)
VALUES (98701, 'Cleanup active', 2, 2, 2, 1), (98702, 'Cleanup inactive', 2, 2, 2, 0),
	(98703, 'Cleanup reactivated', 2, 2, 2, 0);
INSERT INTO mqtt_product_entities (product_id) VALUES (98701), (98702), (98703), (98704), (98705);
SELECT set_eq('SELECT product_id FROM mqtt_state_orphaned_flags WHERE product_id BETWEEN 98701 AND 98705',
	ARRAY[98702, 98703, 98704, 98705], 'The snapshot queues the inactive and missing products for retraction');
UPDATE products SET active = 1 WHERE id = 98703;
UPDATE system_db_changed_time SET changed_time = '2001-02-03 04:05:06+00' WHERE id = 1;

SET LOCAL ROLE :"app_login";
SELECT throws_ok('SELECT public.mqtt_cleanup_orphaned_flag(98702)', '42501', NULL,
	'The request login cannot execute cleanup');
RESET ROLE;

-- A definer must not follow the caller's temporary relations.
CREATE TEMP TABLE products (id integer, active integer);
CREATE TEMP TABLE mqtt_product_entities (product_id integer);
SET LOCAL ROLE :"publisher";
SELECT throws_ok('DELETE FROM public.mqtt_product_entities', '42501', NULL,
	'The publisher cannot delete flags directly');
SELECT lives_ok('SELECT public.mqtt_cleanup_orphaned_flag(98701)', 'Cleanup accepts an active product');
SELECT lives_ok('SELECT public.mqtt_cleanup_orphaned_flag(98703)', 'Cleanup accepts a stale retraction candidate');
SELECT lives_ok('SELECT public.mqtt_cleanup_orphaned_flag(98702)', 'Cleanup accepts an inactive product');
SELECT set_config('victual.trace', 'on', true) \g /dev/null
SELECT lives_ok('SELECT public.mqtt_cleanup_orphaned_flag(98704)', 'Cleanup runs with tracing enabled for a missing product');
SELECT lives_ok('SELECT public.mqtt_cleanup_orphaned_flag(98704)', 'Retrying after the flag is gone succeeds');
RESET ROLE;

SELECT set_eq('SELECT product_id FROM public.mqtt_product_entities WHERE product_id BETWEEN 98701 AND 98705',
	ARRAY[98701, 98703, 98705], 'Cleanup preserves both active flags and the unrelated orphan flag');
SELECT is((SELECT active FROM public.products WHERE id = 98702), 0::smallint, 'Cleanup preserves the inactive product');
SELECT is((SELECT changed_time FROM system_db_changed_time WHERE id = 1), '2001-02-03 04:05:06+00'::timestamptz,
	'Cleanup leaves the installation change time alone');

SELECT * FROM finish();
ROLLBACK;
