-- @runs-as: application
-- The real application login reads the contract but cannot change what other requests will see.
BEGIN;
SELECT plan(9);

SELECT results_eq($$SELECT version FROM victual_auth.error_registry_versions WHERE version = 1$$,
	'VALUES (1)', 'the application can select its supported contract');
SELECT is((SELECT count(*) FROM victual_auth.error_registry WHERE version = 1), 17::bigint,
	'the application can read every v1 entry');
SELECT is((SELECT count(*) FROM victual_auth.native_error_registry WHERE version = 1), 7::bigint,
	'the application can read the native operation mappings');
SELECT ok(has_type_privilege(session_user, 'victual_auth.domain_result', 'USAGE'),
	'the application can use the result type');
SELECT ok(NOT has_type_privilege(:'second_login', 'victual_auth.domain_result', 'USAGE'),
	'a login without a grant has no usage privilege on the type');
SELECT is_empty($$SELECT relname, privilege FROM pg_class
	CROSS JOIN unnest(ARRAY['INSERT', 'UPDATE', 'DELETE', 'TRUNCATE', 'REFERENCES', 'TRIGGER']) AS privilege
	WHERE relnamespace = 'victual_auth'::regnamespace
	AND relname IN ('error_registry_versions', 'error_registry', 'native_error_registry')
	AND has_table_privilege(session_user, oid, privilege)$$,
	'the host has no write or structural privilege on any registry table');
SELECT throws_ok($$INSERT INTO victual_auth.error_registry_versions VALUES (2)$$,
	'42501', NULL, 'the application cannot declare a new version');
SELECT throws_ok($$UPDATE victual_auth.error_registry SET http_status = 400 WHERE code = 'VC004'$$,
	'42501', NULL, 'the application cannot reclassify a principal failure');
SELECT throws_ok($$DELETE FROM victual_auth.native_error_registry WHERE operation = 'object.delete'$$,
	'42501', NULL, 'the application cannot change operation-specific mappings');

SELECT * FROM finish();
ROLLBACK;
