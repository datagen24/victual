-- Draft pgTAP tests for ADR-0059 decision 3c requirement 6, the privilege half, against the
-- spike's SECURITY DEFINER function after the prototype pass dropped and recreated it.
-- Spike only: issue 1179's implementation owns the real tests. Runs as the superuser, which
-- switches to the roles under test with SET LOCAL ROLE inside pg_temp.as_role(). Everything
-- the file changes is rolled back.
--
--   pg_prove --set prefix=spike_ -d <database> tests/requirement6-privileges.sql
--
-- Requirement 6 items covered, in order: a role without the grant is refused; the host role
-- cannot write a table whose write privileges are revoked; EXECUTE is not open to PUBLIC,
-- after a drop and recreate included; each owner role holds nothing beyond what its functions
-- need; search_path schemas and schema-qualified references are trusted and pg_temp is
-- last; a temporary object does not shadow; a role cannot reach another domain's function
-- without a grant; the real application login role is the one tested. The domain-scoped
-- login roles of decision 3d do not exist yet, so victual_app stands in for them.

\set ON_ERROR_STOP on
\if :{?prefix}
\else
  \set prefix spike_
\endif
\set QUIET on
BEGIN;
-- pgTAP goes into a schema of its own, inside this transaction, so its views and functions
-- are not counted among public's objects.
CREATE SCHEMA spike_tap;
CREATE EXTENSION pgtap SCHEMA spike_tap;
SET LOCAL search_path = spike_tap, public, pg_catalog;
SELECT plan(24);

-- Runs $2 as role $1 and returns its single value as text. SET LOCAL inside a function call
-- lasts until RESET ROLE below, or until the subtransaction a failing throws_ok() rolls back.
CREATE FUNCTION pg_temp.as_role(r TEXT, q TEXT) RETURNS TEXT LANGUAGE plpgsql AS $$
DECLARE
	v TEXT;
BEGIN
	EXECUTE format('SET LOCAL ROLE %I', r);
	EXECUTE q INTO v;
	RESET ROLE;
	RETURN v;
END
$$;

CREATE FUNCTION pg_temp.as_role_exec(r TEXT, q TEXT) RETURNS VOID LANGUAGE plpgsql AS $$
BEGIN
	EXECUTE format('SET LOCAL ROLE %I', r);
	EXECUTE q;
	RESET ROLE;
END
$$;

SELECT :'prefix' || 'intruder' AS intruder, :'prefix' || 'stock_owner' AS stock_owner,
       :'prefix' || 'household_owner' AS household_owner \gset
CREATE TEMP TABLE owners AS
SELECT :'prefix' || s AS rolname
FROM unnest(ARRAY['auth_owner', 'access_owner', 'stock_owner', 'household_owner', 'catalog_owner', 'labels_owner', 'events_owner']) AS s;
-- What each owner role may hold, and nothing else: the stock owner reads public.stock for
-- spike_stock_on_hand(), and USAGE on public to reach it.
CREATE TEMP TABLE owner_needs (rolname TEXT, object TEXT, privilege TEXT);
INSERT INTO owner_needs VALUES
	(:'prefix' || 'stock_owner', 'public.stock', 'SELECT'),
	(:'prefix' || 'stock_owner', 'schema public', 'USAGE');

-- 1. A role without the required grant is refused --------------------------------------------

SELECT has_function('public', 'spike_stock_on_hand', ARRAY['integer'], 'the pass created public.spike_stock_on_hand(integer)');
GRANT USAGE ON SCHEMA public TO :"intruder";
SELECT throws_ok(
	format($q$SELECT pg_temp.as_role(%L, 'SELECT public.spike_stock_on_hand(1)')$q$, :'prefix' || 'intruder'),
	'42501', 'permission denied for function spike_stock_on_hand',
	'a role with USAGE on the schema and no EXECUTE grant is refused');
SELECT lives_ok(
	$q$SELECT pg_temp.as_role('victual_app', 'SELECT public.spike_stock_on_hand(1)')$q$,
	'victual_app, which holds the grant, can call it');
SELECT is(
	pg_temp.as_role('victual_app', $q$SELECT public.spike_stock_on_hand((SELECT min(id) FROM public.products))::text$q$),
	(SELECT coalesce(sum(amount), 0)::double precision::text FROM public.stock WHERE product_id = (SELECT min(id) FROM public.products) AND amount > 0),
	'it returns what the owner role reads from public.stock');
REVOKE SELECT ON public.stock FROM :"stock_owner";
SELECT throws_ok(
	$q$SELECT pg_temp.as_role('victual_app', 'SELECT public.spike_stock_on_hand(1)')$q$,
	'42501', 'permission denied for table stock',
	'without the owner role''s SELECT on public.stock the call fails: the owner''s privilege is what the function runs with');
GRANT SELECT ON public.stock TO :"stock_owner";

-- 2. The host role cannot write a table whose write privileges have been revoked ---------------

REVOKE INSERT, UPDATE, DELETE ON public.stock FROM victual_app;
SELECT throws_ok(
	$q$SELECT pg_temp.as_role('victual_app', 'UPDATE public.stock SET amount = amount WHERE false RETURNING 1')$q$,
	'42501', 'permission denied for table stock',
	'victual_app cannot UPDATE public.stock once its write privileges are revoked');
SELECT lives_ok(
	$q$SELECT pg_temp.as_role('victual_app', 'SELECT public.spike_stock_on_hand(1)')$q$,
	'the SECURITY DEFINER entry point still works for victual_app after the revoke');

-- 3. EXECUTE is not open to PUBLIC, including after a drop and recreate ------------------------

SELECT ok(NOT has_function_privilege('public', 'public.spike_stock_on_hand(integer)', 'EXECUTE'),
	'PUBLIC cannot execute spike_stock_on_hand(integer)');
SELECT is(
	(SELECT obj_description('public.spike_stock_on_hand(integer)'::regprocedure, 'pg_proc')),
	'ADR-0060 spike, version 2',
	'the function under test is version 2, which the pass dropped and recreated and whose file has no REVOKE');
SELECT is_empty(
	$q$SELECT p.oid::regprocedure::text FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace
	   WHERE p.prosecdef AND n.nspname NOT IN ('pg_catalog', 'information_schema')
	     AND has_function_privilege('public', p.oid, 'EXECUTE')$q$,
	'no SECURITY DEFINER function outside the system schemas is executable by PUBLIC');
SELECT set_eq(
	$q$SELECT pg_get_userbyid(d.defaclrole)::text FROM pg_default_acl d
	   WHERE d.defaclobjtype = 'f' AND d.defaclnamespace = 0
	     AND NOT EXISTS (SELECT 1 FROM aclexplode(d.defaclacl) a WHERE a.grantee = 0 AND a.privilege_type = 'EXECUTE')$q$,
	$q$SELECT 'victual_migrate' UNION ALL SELECT rolname FROM owners$q$,
	'a global default revokes PUBLIC EXECUTE for victual_migrate and every owner role, so a recreated function starts closed');

-- 4. Each owner role holds nothing beyond what its functions require ---------------------------

SELECT is_empty(
	$q$SELECT rolname FROM pg_roles WHERE rolname IN (SELECT rolname FROM owners)
	   AND (rolcanlogin OR rolinherit OR rolsuper OR rolcreaterole OR rolcreatedb OR rolreplication OR rolbypassrls)$q$,
	'every owner role is NOLOGIN NOINHERIT with no special attribute');
SELECT is((SELECT count(*)::int FROM pg_roles WHERE rolname IN (SELECT rolname FROM owners)), 7, 'all seven owner roles exist');
SELECT is_empty(
	$q$SELECT r.rolname, g.rolname FROM pg_auth_members m JOIN pg_roles r ON r.oid = m.member JOIN pg_roles g ON g.oid = m.roleid
	   WHERE r.rolname IN (SELECT rolname FROM owners)$q$,
	'no owner role is a member of any role');
SELECT is_empty(
	$q$SELECT r.rolname FROM pg_auth_members m JOIN pg_roles r ON r.oid = m.member JOIN pg_roles g ON g.oid = m.roleid
	   WHERE g.rolname IN (SELECT rolname FROM owners) AND r.rolname <> 'victual_migrate'$q$,
	'no role but victual_migrate is a member of an owner role: no application login role can reach an owner''s privileges');
SELECT set_eq(
	$q$SELECT o.rolname, 'public.' || c.relname, p.priv
	   FROM owners o CROSS JOIN pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace AND n.nspname = 'public'
	   CROSS JOIN unnest(ARRAY['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'TRUNCATE', 'REFERENCES', 'TRIGGER']) AS p(priv)
	   WHERE c.relkind IN ('r', 'v', 'p', 'm') AND has_table_privilege(o.rolname, c.oid, p.priv)
	   UNION ALL
	   SELECT o.rolname, 'schema ' || s.nspname, p.priv
	   FROM owners o CROSS JOIN pg_namespace s CROSS JOIN unnest(ARRAY['USAGE', 'CREATE']) AS p(priv)
	   WHERE s.nspname NOT LIKE 'pg\_%' AND s.nspname NOT IN ('information_schema', 'spike_tap') AND has_schema_privilege(o.rolname, s.oid, p.priv)$q$,
	$q$SELECT rolname, object, privilege FROM owner_needs$q$,
	'the owner roles hold exactly the table and schema privileges their functions need');
SELECT is_empty(
	$q$SELECT o.rolname, p.priv FROM owners o CROSS JOIN unnest(ARRAY['CREATE', 'TEMP', 'CONNECT']) AS p(priv)
	   WHERE has_database_privilege(o.rolname, current_database(), p.priv)$q$,
	'no owner role holds CREATE, TEMP or CONNECT on the database');

-- 5. search_path and schema-qualified references are trusted, and pg_temp is last ------------

SELECT is_empty(
	$q$SELECT p.oid::regprocedure::text FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace
	   WHERE p.prosecdef AND n.nspname = 'public'
	     AND NOT coalesce((SELECT (string_to_array(substr(c, 13), ', '))[array_upper(string_to_array(substr(c, 13), ', '), 1)] = 'pg_temp'
	                       FROM unnest(p.proconfig) AS c WHERE c LIKE 'search\_path=%'), false)$q$,
	'every SECURITY DEFINER function sets search_path with pg_temp listed last');
SELECT is_empty(
	$q$SELECT p.oid::regprocedure::text, s
	   FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace,
	        unnest(p.proconfig) AS c, unnest(string_to_array(substr(c, 13), ', ')) AS s
	   WHERE p.prosecdef AND n.nspname = 'public' AND c LIKE 'search\_path=%' AND s <> 'pg_temp'
	     AND (has_schema_privilege('victual_app', s, 'CREATE')
	          OR EXISTS (SELECT 1 FROM pg_roles r WHERE r.rolcanlogin AND NOT r.rolsuper AND r.rolname <> 'victual_migrate'
	                     AND has_schema_privilege(r.rolname, s, 'CREATE')))$q$,
	'no schema in a SECURITY DEFINER search_path but pg_temp lets victual_app or another application login role CREATE');
SELECT is_empty(
	$q$SELECT p.oid::regprocedure::text, q.nspname
	   FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace
	   CROSS JOIN LATERAL regexp_matches(p.prosrc, '\m([a-z_][a-z0-9_]*)\.[a-z_"]', 'g') AS m
	   JOIN pg_namespace q ON q.nspname = m[1]
	   WHERE p.prosecdef AND n.nspname = 'public'
	     AND (has_schema_privilege('victual_app', q.oid, 'CREATE')
	          OR EXISTS (SELECT 1 FROM pg_roles r WHERE r.rolcanlogin AND NOT r.rolsuper AND r.rolname <> 'victual_migrate'
	                     AND has_schema_privilege(r.rolname, q.oid, 'CREATE')))$q$,
	'every schema a SECURITY DEFINER body names in a qualified reference is closed to CREATE by application login roles');

-- 6. A temporary object with the same name does not shadow the protected one -------------------

SELECT ok(NOT has_database_privilege('victual_app', current_database(), 'TEMP'),
	'victual_app holds no TEMP on the database, so it cannot create a shadowing object at all');
GRANT TEMP ON DATABASE :"DBNAME" TO victual_app;
SELECT lives_ok(
	$q$SELECT pg_temp.as_role_exec('victual_app', 'CREATE TEMP TABLE stock AS SELECT product_id, 999999::numeric AS amount FROM public.stock UNION ALL SELECT id, 999999 FROM public.products')$q$,
	'with TEMP granted for this test only, victual_app creates a temporary table named stock');
SELECT is(
	pg_temp.as_role('victual_app', $q$SELECT public.spike_stock_on_hand((SELECT min(id) FROM public.products))::text$q$),
	(SELECT coalesce(sum(amount), 0)::double precision::text FROM public.stock WHERE product_id = (SELECT min(id) FROM public.products) AND amount > 0),
	'the function still reads public.stock, not the caller''s temporary stock');

-- 7. Another domain's function is out of reach without an explicit grant -----------------------

CREATE FUNCTION public.spike_household_probe() RETURNS INTEGER LANGUAGE sql SECURITY DEFINER
	SET search_path = pg_catalog, pg_temp AS $$ SELECT 1 $$;
REVOKE ALL ON FUNCTION public.spike_household_probe() FROM PUBLIC;
ALTER FUNCTION public.spike_household_probe() OWNER TO :"household_owner";
SELECT throws_ok(
	$q$SELECT pg_temp.as_role('victual_app', 'SELECT public.spike_household_probe()')$q$,
	'42501', 'permission denied for function spike_household_probe',
	'victual_app cannot execute a household-domain function it holds no grant on');

SELECT * FROM finish();
ROLLBACK;
