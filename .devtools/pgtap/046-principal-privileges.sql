-- @runs-as: application
--
-- migrations/0324.pgsql.php and victual_auth.*.sql (issue #1179, ADR-0063 decisions 5, 6 and 12):
-- what the application's login and the owner roles can reach of the transaction principal. It is
-- read from the catalog, as the application's own login, and tried where trying says more.
-- 043-managed-schema-privileges.sql holds the rules every managed function keeps to.

BEGIN;

SELECT plan(34);

CREATE TEMP VIEW owner_roles AS
SELECT r.oid, r.rolname, substr(r.rolname, length(current_setting('probe.prefix', true)) + 1) AS purpose
FROM pg_roles r WHERE r.rolname IN (SELECT current_setting('probe.prefix', true) || area || '_owner' FROM unnest(ARRAY['auth', 'access', 'stock', 'household', 'catalog', 'labels', 'events']) AS area);
SELECT set_config('probe.prefix', :'role_prefix', true) \g /dev/null

-- The mechanism's functions.
CREATE TEMP VIEW mechanism AS
SELECT p.oid, p.proname, p.prosecdef, p.proowner, p.proconfig, p.proacl FROM pg_proc p WHERE p.pronamespace = 'victual_auth'::regnamespace;

-- The application's login ---------------------------------------------------------------------------

SELECT throws_ok('SELECT * FROM victual_auth.principal_context', '42501', NULL, 'application: cannot read the context table');
SELECT throws_ok($$INSERT INTO victual_auth.principal_context VALUES (pg_current_xact_id(), pg_backend_pid(), 'user_session', 9001, NULL, NULL, 9011, 'none', NULL, false)$$,
	'42501', NULL, 'application: cannot insert into it');
SELECT throws_ok('UPDATE victual_auth.principal_context SET user_id = 9001', '42501', NULL, 'application: cannot update it');
SELECT throws_ok('DELETE FROM victual_auth.principal_context', '42501', NULL, 'application: cannot delete from it');
SELECT throws_ok('TRUNCATE victual_auth.principal_context', '42501', NULL, 'application: cannot empty it');
SELECT throws_ok($$SELECT victual_auth.record('user_session', 9001, NULL, NULL, 9011, NULL, false)$$, '42501', NULL, 'application: cannot execute record()');
SELECT throws_ok($$UPDATE victual_auth.api_key_types SET class = 'user_issued', package = NULL$$, '42501', NULL, 'application: cannot reclassify a key type');
SELECT throws_ok($$INSERT INTO victual_auth.package_versions VALUES ('special-key/label-worker', 1, '{STOCK_VIEW}')$$, '42501', NULL, 'application: cannot write a package');
SELECT throws_ok($$UPDATE victual_auth.oauth_scope_permissions SET write_scope = true$$,
	'42501', NULL, 'application: cannot change the OAuth scope registry');
SELECT throws_ok('SELECT * FROM victual_auth.oauth_scope_permissions',
	'42501', NULL, 'application: no direct registry access');
SELECT throws_ok('SELECT * FROM victual_auth.role_binding', '42501', NULL, 'application: cannot read the role binding');
SELECT set_eq('SELECT proname::TEXT FROM mechanism WHERE has_function_privilege(oid, ''EXECUTE'')',
	ARRAY['add_package_version', 'current_principal', 'effective_leaves', 'establish_api_key', 'establish_session', 'establish_service', 'establish_token', 'holds', 'sweep'],
	'application: may execute the entry points, the readers, package creation and sweep(), and nothing else');
SELECT throws_ok($$INSERT INTO fixture_notes (body, principal_type) VALUES ('x', 'x')$$, '42501', NULL, 'application: cannot write a table whose writes go through a function');
SELECT is((SELECT count(*)::INTEGER FROM pg_auth_members WHERE member = session_user::regrole), 0, 'application: a member of no role');
SELECT throws_ok(format('SET ROLE %I', rolname), '42501', NULL, 'application: cannot become ' || purpose) FROM owner_roles ORDER BY purpose;

-- Functions -----------------------------------------------------------------------------------------

SELECT is_empty('SELECT proname FROM mechanism WHERE NOT prosecdef OR proowner <> (SELECT oid FROM owner_roles WHERE purpose = ''auth_owner'')',
	'functions: each runs as the authorization owner');
SELECT is_empty('SELECT proname FROM mechanism WHERE proconfig IS DISTINCT FROM ARRAY[''search_path=pg_catalog, pg_temp'']',
	'functions: each searches pg_catalog and then pg_temp');
SELECT is_empty($$SELECT p.oid::regprocedure FROM pg_proc p, aclexplode(coalesce(p.proacl, acldefault('f', p.proowner))) AS a
	WHERE (p.pronamespace = 'victual_auth'::regnamespace OR (p.pronamespace = 'public'::regnamespace AND p.proname LIKE 'fixture\_%')) AND a.grantee = 0$$,
	'functions: PUBLIC can execute none, one dropped and made again without a REVOKE included');
SELECT set_eq($$SELECT m.proname || ' ' || o.purpose FROM mechanism m, owner_roles o WHERE o.purpose <> 'auth_owner' AND has_function_privilege(o.oid, m.oid, 'EXECUTE')$$,
	$$SELECT f || ' ' || a || '_owner' FROM unnest(ARRAY['current_principal', 'effective_leaves', 'holds', 'require_write']) AS f, unnest(ARRAY['access', 'stock', 'household', 'catalog', 'labels']) AS a
		UNION ALL SELECT 'user_leaves access_owner'$$,
	'functions: an area owner may ask who is acting and what they hold, and establish nothing');
SELECT is_empty(format($$SELECT proname FROM mechanism WHERE has_function_privilege(%L, oid, 'EXECUTE')$$, :'second_login'), 'functions: another login may execute none until it is given leave');

-- Owner roles ---------------------------------------------------------------------------------------

SELECT is((SELECT count(*)::INTEGER FROM owner_roles), 7, 'owners: there are seven');
SELECT is_empty('SELECT rolname FROM pg_roles WHERE oid IN (SELECT oid FROM owner_roles) AND (rolcanlogin OR rolinherit OR rolsuper OR rolbypassrls OR rolcreaterole OR rolcreatedb OR rolreplication)',
	'owners: none can log in, inherits or administers');
SELECT is_empty('SELECT member::regrole FROM pg_auth_members WHERE member IN (SELECT oid FROM owner_roles)', 'owners: none is a member of a role');
SELECT is_empty('SELECT o.rolname, n.nspname FROM owner_roles o, pg_namespace n WHERE has_schema_privilege(o.oid, n.oid, ''CREATE'')', 'owners: none can create in any schema');
SELECT set_eq($$
	SELECT o.purpose || ' ' || c.relname || ' ' || a.privilege_type FROM pg_class c, aclexplode(c.relacl) AS a, owner_roles o WHERE a.grantee = o.oid
	UNION ALL
	SELECT o.purpose || ' ' || c.relname || '.' || t.attname || ' ' || a.privilege_type
	FROM pg_attribute t JOIN pg_class c ON c.oid = t.attrelid, aclexplode(t.attacl) AS a, owner_roles o WHERE a.grantee = o.oid$$,
	ARRAY['auth_owner principal_context SELECT', 'auth_owner principal_context INSERT', 'auth_owner principal_context DELETE',
		'auth_owner auth_audit DELETE', 'auth_owner auth_audit.occurred_at SELECT',
		'auth_owner api_key_types SELECT', 'auth_owner package_versions SELECT', 'auth_owner user_permissions_resolved SELECT',
		'auth_owner oauth_scope_permissions SELECT',
		'auth_owner oauth_clients.id SELECT', 'auth_owner oauth_clients.client_id SELECT', 'auth_owner oauth_clients.registration_active SELECT',
		'auth_owner oauth_grants.id SELECT', 'auth_owner oauth_grants.user_id SELECT', 'auth_owner oauth_grants.oauth_client_id SELECT',
		'auth_owner oauth_grants.scope_ceiling SELECT', 'auth_owner oauth_grants.revoked_at SELECT',
		'auth_owner user_identities.user_id SELECT', 'auth_owner user_identities.issuer SELECT', 'auth_owner user_identities.subject SELECT',
		'auth_owner api_key_permissions_resolved SELECT', 'auth_owner api_keys.scoped SELECT',
		'auth_owner users.id SELECT', 'auth_owner users.disabled_at SELECT', 'auth_owner users.kind SELECT',
		'auth_owner sessions.id SELECT', 'auth_owner sessions.user_id SELECT', 'auth_owner sessions.expires SELECT',
		'auth_owner api_keys.id SELECT', 'auth_owner api_keys.user_id SELECT', 'auth_owner api_keys.expires SELECT', 'auth_owner api_keys.key_type SELECT', 'auth_owner api_keys.read_only SELECT',
		'auth_owner permission_hierarchy.id SELECT', 'auth_owner permission_hierarchy.name SELECT', 'auth_owner permission_hierarchy.parent SELECT',
		'auth_owner user_permissions.user_id SELECT', 'auth_owner user_permissions.permission_id SELECT',
		'auth_owner user_roles_resolved SELECT', 'auth_owner package_versions INSERT',
		'auth_owner service_accounts SELECT', 'auth_owner service_credentials SELECT', 'auth_owner retired_package_versions SELECT',
		'auth_owner service_credentials.service_account_id INSERT', 'auth_owner service_credentials.api_key_id INSERT',
		'auth_owner service_credentials.package INSERT', 'auth_owner service_credentials.version INSERT',
		'auth_owner service_credentials.maximum_package INSERT', 'auth_owner service_credentials.version UPDATE',
		'auth_owner service_credentials_id_seq USAGE',
		'auth_owner role_permissions.role_id SELECT', 'auth_owner role_permissions.permission_id SELECT',
		'auth_owner label_worker_credentials.api_key_id SELECT', 'auth_owner label_worker_credentials.worker_id SELECT',
		'auth_owner label_worker_credentials.session_id SELECT', 'auth_owner label_worker_credentials.consumed_at SELECT',
		'auth_owner label_worker_sessions.id SELECT', 'auth_owner label_worker_sessions.expires_at SELECT', 'auth_owner label_worker_sessions.revoked_at SELECT',
		'auth_owner label_workers.id SELECT', 'auth_owner label_workers.active SELECT',
		'catalog_owner products.id SELECT', 'catalog_owner products.active SELECT', 'catalog_owner products.row_created_timestamp UPDATE',
		'catalog_owner mqtt_product_entities.product_id SELECT', 'catalog_owner mqtt_product_entities DELETE',
		'catalog_owner mqtt_product_entities.row_created_timestamp UPDATE',
		'stock_owner fixture_notes SELECT', 'stock_owner fixture_notes INSERT',
		'events_owner event_types SELECT', 'events_owner outbox.id SELECT',
		'events_owner outbox.event_type INSERT', 'events_owner outbox.event_version INSERT', 'events_owner outbox.payload INSERT'],
	'owners: each holds exactly what its functions use');

-- Schemas -------------------------------------------------------------------------------------------

SELECT is_empty($$
	SELECT r.rolname, n FROM pg_roles r, unnest(ARRAY['pg_catalog', 'public', 'victual_auth']) AS n
	WHERE r.rolcanlogin AND NOT r.rolsuper AND has_schema_privilege(r.oid, n, 'CREATE')
		AND r.oid <> (SELECT nspowner FROM pg_namespace WHERE nspname = 'victual_auth')$$,
	'schemas: no login but the migrating role can create in one these functions name');
SELECT is((SELECT count(DISTINCT nspowner)::INTEGER FROM pg_namespace WHERE nspname IN ('public', 'victual_auth')), 1, 'schemas: the migrating role owns both');
SELECT is((SELECT relpersistence::TEXT FROM pg_class WHERE oid = 'victual_auth.principal_context'::regclass), 'u', 'context table: it is not logged');

SELECT * FROM finish();
ROLLBACK;
