-- migrations/0322.pgsql.php and db/pgsql/schema/ (issue #1157, ADR-0060 decisions 3 and 6, ADR-0063
-- decisions 5 to 7): who owns, may execute and may read what the migration runner put in place.
--
-- run-tests.sh migrates this database as the migrating role that deploy/postgres/roles.sql made, and
-- passes the application login's name in app_login. The CI suite job uses names that are not the
-- defaults. The others come from victual_auth.role_binding, as they do in a deployment. What the
-- runner does to these privileges when it replaces an object, or drops and creates it again, is
-- tests/Pgsql/ManagedSchemaPassTest.php, which can run the runner.
--
-- The file changes roles, so everything is in one transaction that rolls back.

BEGIN;

SELECT plan(35);

CREATE FUNCTION pg_temp.bound(wanted TEXT) RETURNS NAME LANGUAGE sql AS
$$ SELECT role_name::NAME FROM victual_auth.role_binding WHERE purpose = wanted $$;

-- Extensions' functions, pgTAP's own among them, are not ours to grant.
CREATE TEMP VIEW own_functions AS
SELECT p.oid, p.proname, p.prosecdef, p.proowner, p.proconfig, p.proacl
FROM pg_proc p
WHERE p.pronamespace IN ('public'::regnamespace, 'victual_auth'::regnamespace)
	AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.classid = 'pg_proc'::regclass AND d.objid = p.oid AND d.deptype = 'e');

CREATE TEMP VIEW owner_roles AS
SELECT purpose, role_name::NAME AS role_name FROM victual_auth.role_binding WHERE purpose LIKE '%\_owner';

-- Only these views and exact function signatures are publication entry points.
CREATE TEMP VIEW publisher_views AS
SELECT unnest(ARRAY['public.mqtt_state_products', 'public.mqtt_state_shopping_list', 'public.mqtt_state_earliest',
	'public.mqtt_state_stock_dates', 'public.mqtt_state_orphaned_flags']::regclass[])::oid AS oid;

CREATE TEMP VIEW publisher_functions AS
SELECT unnest(ARRAY['public.mqtt_state_due_counts(date,date)', 'public.victual_local_to_instant(timestamp,text,boolean)',
	'public.mqtt_cleanup_orphaned_flag(integer)']::regprocedure[])::oid AS oid;

-- The roles ---------------------------------------------------------------------------------------

SELECT is((SELECT COUNT(*)::INTEGER FROM victual_auth.role_binding), 10, 'binding: ten purposes are bound');
SELECT is((SELECT COUNT(*)::INTEGER FROM owner_roles), 7, 'binding: seven of them are owner roles');
SELECT is(pg_temp.bound('app'), :'app_login'::NAME, 'binding: the application is bound to the login the suite was given');
SELECT is((SELECT COUNT(*)::INTEGER FROM pg_tables WHERE schemaname = 'public' AND tableowner <> pg_temp.bound('migrate')), 0,
	'migrating role: owns every table');
SELECT is((SELECT COUNT(*)::INTEGER FROM pg_roles r JOIN owner_roles o ON o.role_name = r.rolname WHERE r.rolcanlogin OR r.rolinherit OR r.rolsuper OR r.rolcreaterole OR r.rolbypassrls), 0,
	'owner roles: none can log in, inherit or administer');
SELECT is((SELECT COUNT(*)::INTEGER FROM owner_roles WHERE pg_has_role(pg_temp.bound('app'), role_name, 'MEMBER')), 0,
	'application role: a member of no owner role');
SELECT ok(NOT pg_has_role(pg_temp.bound('app'), pg_temp.bound('migrate'), 'MEMBER'), 'application role: not a member of the migrating role');

-- ADR-0071: a separate login, without application or owner rights.
SELECT ok(has_database_privilege(pg_temp.bound('mqtt_publisher'), current_database(), 'CONNECT')
	AND has_schema_privilege(pg_temp.bound('mqtt_publisher'), 'public', 'USAGE')
	AND NOT has_database_privilege(pg_temp.bound('mqtt_publisher'), current_database(), 'CREATE')
	AND NOT has_schema_privilege(pg_temp.bound('mqtt_publisher'), 'public', 'CREATE')
	AND NOT has_schema_privilege(pg_temp.bound('mqtt_publisher'), 'victual_auth', 'USAGE'),
	'publisher: can connect and use public, without DDL or the principal schema');
SELECT is_empty($$SELECT roleid FROM pg_auth_members WHERE member = (SELECT oid FROM pg_roles WHERE rolname = pg_temp.bound('mqtt_publisher'))$$,
	'publisher: no memberships, including roles reachable through SET ROLE');
SELECT is_empty($$
	SELECT c.relname FROM pg_class c WHERE c.relnamespace = 'public'::regnamespace AND c.relkind IN ('r', 'p', 'v', 'm', 'f')
	-- pgTAP adds diagnostic views with PUBLIC grants to the test database.
	AND NOT EXISTS (SELECT 1 FROM pg_depend d JOIN pg_extension e ON e.oid = d.refobjid
		WHERE d.classid = 'pg_class'::regclass AND d.objid = c.oid AND d.deptype = 'e' AND e.extname = 'pgtap')
	AND c.oid <> 'public.mqtt_published_entities'::regclass
	AND ((c.oid NOT IN (SELECT oid FROM publisher_views) AND has_any_column_privilege(pg_temp.bound('mqtt_publisher'), c.oid, 'SELECT'))
		OR has_any_column_privilege(pg_temp.bound('mqtt_publisher'), c.oid, 'INSERT, UPDATE, REFERENCES')
		OR has_table_privilege(pg_temp.bound('mqtt_publisher'), c.oid, 'DELETE, TRUNCATE, TRIGGER'))$$,
	'publisher: no direct data access beyond the five published views and the ledger');
SELECT set_eq($$
	SELECT privilege FROM unnest(ARRAY['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'TRUNCATE', 'REFERENCES', 'TRIGGER']) privilege
	WHERE has_table_privilege(pg_temp.bound('mqtt_publisher'), 'public.mqtt_published_entities', privilege)$$,
	$$VALUES ('SELECT'), ('DELETE')$$, 'publisher: can read and delete whole ledger rows');
SELECT set_eq($$
	SELECT attname::TEXT, privilege FROM pg_attribute CROSS JOIN unnest(ARRAY['INSERT', 'UPDATE', 'REFERENCES']) privilege
	WHERE attrelid = 'public.mqtt_published_entities'::regclass AND attnum > 0 AND NOT attisdropped
	AND has_column_privilege(pg_temp.bound('mqtt_publisher'), attrelid, attnum, privilege)$$,
	$$VALUES ('object_id', 'INSERT'), ('payload_hash', 'INSERT'), ('payload_hash', 'UPDATE')$$,
	'publisher: inserts only object IDs and hashes and updates only hashes');
SELECT set_eq($$
	SELECT relname::TEXT, privilege FROM pg_class CROSS JOIN unnest(ARRAY['USAGE', 'SELECT', 'UPDATE']) privilege
	WHERE relnamespace = 'public'::regnamespace AND relkind = 'S'
	AND has_sequence_privilege(pg_temp.bound('mqtt_publisher'), oid, privilege)$$,
	$$VALUES ('mqtt_published_entities_id_seq', 'USAGE')$$, 'publisher: can use only the ledger sequence');
SELECT is_empty($$
	SELECT 1 FROM (
		SELECT relacl AS acl FROM pg_class WHERE oid IN ('public.mqtt_published_entities'::regclass, 'public.mqtt_published_entities_id_seq'::regclass)
		UNION ALL SELECT attacl FROM pg_attribute WHERE attrelid = 'public.mqtt_published_entities'::regclass
	) grants, aclexplode(grants.acl) a WHERE a.grantee = 0 OR (a.grantee = (SELECT oid FROM pg_roles WHERE rolname = pg_temp.bound('mqtt_publisher')) AND a.is_grantable)$$,
	'ledger: PUBLIC has no privileges and the publisher cannot delegate its grants');
SELECT is_empty($$SELECT oid::regclass FROM publisher_views WHERE NOT has_table_privilege(pg_temp.bound('mqtt_publisher'), oid, 'SELECT')$$,
	'publisher: can read all five published views');
SELECT set_eq($$SELECT oid FROM own_functions WHERE has_function_privilege(pg_temp.bound('mqtt_publisher'), oid, 'EXECUTE')$$,
	$$SELECT oid FROM publisher_functions$$, 'publisher: can execute exactly the count, time conversion and cleanup functions');

-- Functions ---------------------------------------------------------------------------------------

SELECT cmp_ok((SELECT COUNT(*)::INTEGER FROM own_functions), '>', 100, 'functions: there are some to check');
SELECT is_empty($$SELECT proname FROM own_functions WHERE has_function_privilege('public', oid, 'EXECUTE')$$,
	'functions: PUBLIC can execute none');
SELECT is_empty($$SELECT proname FROM own_functions WHERE NOT prosecdef AND NOT has_function_privilege(pg_temp.bound('app'), oid, 'EXECUTE')$$,
	'functions: the application can execute every one that runs with its caller''s privileges');
SELECT is_empty($$
	SELECT DISTINCT f.proname
	FROM pg_rewrite r JOIN pg_depend d ON d.classid = 'pg_rewrite'::regclass AND d.objid = r.oid AND d.refclassid = 'pg_proc'::regclass
		JOIN pg_class c ON c.oid = r.ev_class AND c.relnamespace = 'public'::regnamespace JOIN own_functions f ON f.oid = d.refobjid
	WHERE NOT has_function_privilege(pg_temp.bound('app'), f.oid, 'EXECUTE')$$,
	'functions: the application can execute every one that a view calls');
SELECT is_empty($$SELECT proname FROM own_functions WHERE prosecdef AND proowner = pg_temp.bound('migrate')::regrole$$,
	'SECURITY DEFINER: the migrating role owns none');
SELECT is_empty($$SELECT proname FROM own_functions WHERE prosecdef AND proowner NOT IN (SELECT role_name::regrole FROM owner_roles)$$,
	'SECURITY DEFINER: an owner role owns each');
SELECT is_empty($$SELECT proname FROM own_functions WHERE prosecdef AND NOT coalesce(EXISTS (SELECT 1 FROM unnest(proconfig) AS s WHERE s ~ '^search_path=.*pg_temp$'), false)$$,
	'SECURITY DEFINER: each has a search_path that ends in pg_temp');
SELECT is_empty($$
	SELECT f.proname, a.grantee::regrole FROM own_functions f, aclexplode(coalesce(f.proacl, acldefault('f', f.proowner))) AS a
	WHERE a.grantee NOT IN (f.proowner, pg_temp.bound('app')::regrole) AND NOT f.prosecdef
		AND NOT (a.grantee = pg_temp.bound('catalog_owner')::regrole
			AND f.oid IN ('public.victual_tracing()'::regprocedure, 'public.victual_trace(text,text,jsonb)'::regprocedure)
			AND a.privilege_type = 'EXECUTE' AND NOT a.is_grantable)
		AND NOT (a.grantee = (SELECT oid FROM pg_roles WHERE rolname = pg_temp.bound('mqtt_publisher')) AND f.oid IN (SELECT oid FROM publisher_functions)
			AND a.privilege_type = 'EXECUTE' AND NOT a.is_grantable)$$,
	'functions: plain function grants are limited to their declared callers');

-- Views and the runner's records ------------------------------------------------------------------

SELECT is_empty($$
	SELECT c.relname, a.grantee::regrole FROM pg_class c, aclexplode(coalesce(c.relacl, acldefault('r', c.relowner))) AS a
	WHERE c.relnamespace = 'public'::regnamespace AND c.relkind = 'v' AND a.grantee NOT IN (c.relowner, pg_temp.bound('app')::regrole)
		AND NOT (a.grantee = (SELECT oid FROM pg_roles WHERE rolname = pg_temp.bound('mqtt_publisher')) AND c.oid IN (SELECT oid FROM publisher_views)
			AND a.privilege_type = 'SELECT' AND NOT a.is_grantable)
		AND NOT (c.relname IN ('user_permissions_resolved', 'user_roles_resolved', 'api_key_permissions_resolved')
			AND a.grantee = pg_temp.bound('auth_owner')::regrole AND a.privilege_type = 'SELECT')
		AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.classid = 'pg_class'::regclass AND d.objid = c.oid AND d.deptype = 'e')$$,
	'views: only the owner, application and named readers hold grants');
SELECT is_empty($$
	SELECT t FROM unnest(ARRAY['schema_objects', 'schema_image', 'schema_release', 'schema_drift', 'schema_pins', 'schema_post_commit_steps']) AS t
	WHERE NOT has_table_privilege(pg_temp.bound('app'), t, 'SELECT')$$,
	'runner''s records: the application can read them');
SELECT is_empty($$
	SELECT t FROM unnest(ARRAY['schema_objects', 'schema_image', 'schema_release', 'schema_drift', 'schema_pins', 'schema_post_commit_steps']) AS t
	WHERE has_table_privilege(pg_temp.bound('app'), t, 'INSERT, UPDATE, DELETE, TRUNCATE')$$,
	'runner''s records: the application can change none');
SELECT ok(NOT has_table_privilege(pg_temp.bound('app'), 'victual_auth.role_binding', 'SELECT, INSERT, UPDATE, DELETE, TRUNCATE'), 'role binding: the application can neither read nor change it');

-- Schemas -----------------------------------------------------------------------------------------

SELECT is_empty($$SELECT role_name FROM owner_roles WHERE has_schema_privilege(role_name, 'public', 'CREATE') OR has_schema_privilege(role_name, 'victual_auth', 'CREATE')$$,
	'schemas: no owner role keeps CREATE');
SELECT ok(NOT has_schema_privilege(pg_temp.bound('app'), 'public', 'CREATE'), 'schemas: the application cannot create');

-- What a function gets that is created from now on -------------------------------------------------

GRANT CREATE ON SCHEMA public TO CURRENT_USER;
SELECT set_config('probe.migrate', pg_temp.bound('migrate')::TEXT, true), set_config('probe.owner', pg_temp.bound('stock_owner')::TEXT, true);

DO $$
BEGIN
	EXECUTE format('SET LOCAL ROLE %I', current_setting('probe.migrate'));
	CREATE FUNCTION public.probe_by_migrate() RETURNS INTEGER LANGUAGE sql AS 'SELECT 1';
	EXECUTE format('GRANT USAGE, CREATE ON SCHEMA public TO %I', current_setting('probe.owner'));
	-- By way of the migrating role: this is what lets the runner create an owner's function.
	EXECUTE format('SET LOCAL ROLE %I', current_setting('probe.owner'));
	CREATE FUNCTION public.probe_by_owner() RETURNS INTEGER LANGUAGE sql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS 'SELECT 1';
	RESET ROLE;
END
$$;

SELECT ok(has_function_privilege(pg_temp.bound('app'), 'public.probe_by_migrate()', 'EXECUTE'),
	'defaults: the application may execute what the migrating role creates');
SELECT ok(NOT has_function_privilege('public', 'public.probe_by_migrate()', 'EXECUTE'), 'defaults: PUBLIC may not');
SELECT ok(NOT has_function_privilege(pg_temp.bound('app'), 'public.probe_by_owner()', 'EXECUTE'),
	'defaults: the application may not execute what an owner role creates');
SELECT ok(NOT has_function_privilege('public', 'public.probe_by_owner()', 'EXECUTE'), 'defaults: neither may PUBLIC');
SELECT is_empty($$
	SELECT r.rolname FROM (SELECT role_name FROM owner_roles UNION SELECT pg_temp.bound('migrate')) AS w(role_name) JOIN pg_roles r ON r.rolname = w.role_name
	WHERE NOT EXISTS (SELECT 1 FROM pg_default_acl d WHERE d.defaclrole = r.oid AND d.defaclnamespace = 0 AND d.defaclobjtype = 'f'
		AND NOT EXISTS (SELECT 1 FROM aclexplode(d.defaclacl) AS a WHERE a.grantee = 0))$$,
	'defaults: every role that creates functions has the server-wide default for PUBLIC taken away');

SELECT * FROM finish();
ROLLBACK;
