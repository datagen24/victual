-- Spike probes, run as the application LOGIN role (<pfx>app), never as a superuser.
--
--   psql -v ON_ERROR_STOP=1 -v pfx=victual_ -f probes.sql   (connected as <pfx>app)
--
-- Each probe prints "ok N - ..." as a notice; a failed probe raises and stops the script with a
-- non-zero exit. Notices are not transactional, so probes inside rolled-back transactions still
-- report. The helpers live in pg_temp for this psql session only; the mechanism uses no session
-- state.
\set ON_ERROR_STOP on
\set QUIET on
\pset tuples_only on
\pset format unaligned
SET client_min_messages = notice;
SELECT :'pfx' || 'app' AS r_app, :'pfx' || 'auth_owner' AS r_auth, :'pfx' || 'stock_owner' AS r_stock,
       :'pfx' || 'migrate' AS r_migrate
\gset

CREATE SEQUENCE pg_temp.probe_no;
CREATE FUNCTION pg_temp.ok(passed BOOLEAN, label TEXT) RETURNS VOID LANGUAGE plpgsql AS $$
BEGIN
	IF passed IS DISTINCT FROM true THEN RAISE EXCEPTION 'not ok - %', label; END IF;
	RAISE NOTICE 'ok % - %', nextval('pg_temp.probe_no'), label;
END $$;
-- Runs sql in a subtransaction and expects it to fail with sqlstate.
CREATE FUNCTION pg_temp.throws(sql TEXT, want TEXT, label TEXT) RETURNS VOID LANGUAGE plpgsql AS $$
BEGIN
	EXECUTE sql;
	RAISE EXCEPTION 'not ok - % (no error)', label;
EXCEPTION WHEN OTHERS THEN
	IF SQLERRM LIKE 'not ok - %' THEN RAISE; END IF;
	IF SQLSTATE <> want THEN RAISE EXCEPTION 'not ok - % (got % %, wanted %)', label, SQLSTATE, SQLERRM, want; END IF;
	RAISE NOTICE 'ok % - % [%]', nextval('pg_temp.probe_no'), label, SQLSTATE;
END $$;
CREATE FUNCTION pg_temp.actor() RETURNS TEXT LANGUAGE sql AS $$
	SELECT p.principal_type || ':' || COALESCE(p.user_id::TEXT, 'svc' || p.service_account_id) FROM victual_auth.current_principal() p
$$;

\echo '# connection'
SELECT pg_temp.ok(current_user = :'r_app' AND session_user = :'r_app', 'connected as the application login role ' || :'r_app');
SELECT pg_temp.ok(NOT rolsuper AND NOT rolbypassrls AND NOT rolcreaterole AND NOT rolinherit, 'it is not superuser, BYPASSRLS, CREATEROLE or INHERIT')
FROM pg_roles WHERE rolname = current_user;
SELECT pg_temp.ok(current_setting('server_version_num')::INT >= 150000, 'server ' || version());

\echo '# requirement 2: a missing actor fails closed'
SELECT pg_temp.throws($$SELECT victual_auth.current_principal()$$, 'VC001', 'no context, no xid: refused');
BEGIN;
CREATE TEMP TABLE scratch (x INT) ON COMMIT DROP;
INSERT INTO scratch VALUES (1);
SELECT pg_temp.ok(pg_current_xact_id_if_assigned() IS NOT NULL, 'transaction now has an xid');
SELECT pg_temp.throws($$SELECT victual_auth.holds('NOTES_READ')$$, 'VC001', 'xid assigned, no context: holds() refused');
SELECT pg_temp.throws($$SELECT public.add_note('x')$$, 'VC001', 'xid assigned, no context: domain write refused');
ROLLBACK;

\echo '# requirement 2: set once per transaction'
BEGIN;
SELECT victual_auth.establish_session(11);
SELECT pg_temp.ok(pg_temp.actor() = 'user_session:1', 'session 11 establishes user 1');
SELECT pg_temp.throws($$SELECT victual_auth.establish_session(12)$$, 'VC002', 'a second assignment (another user) is refused');
SELECT pg_temp.throws($$SELECT victual_auth.establish_session(11)$$, 'VC002', 'a second assignment (same user) is refused');
SELECT pg_temp.ok(pg_temp.actor() = 'user_session:1', 'actor unchanged after refused assignments');
COMMIT;

\echo '# requirement 2: savepoints'
BEGIN;
SAVEPOINT a;
\set ON_ERROR_STOP off
SELECT victual_auth.establish_session(12);
\set ON_ERROR_STOP on
ROLLBACK TO SAVEPOINT a;
SELECT :'LAST_ERROR_SQLSTATE' = 'VC003' AS refused_in_savepoint \gset
SELECT pg_temp.ok(:'refused_in_savepoint', 'establishing inside a savepoint is refused (raw statement, ' || :'LAST_ERROR_SQLSTATE' || ')');
SELECT pg_temp.throws($$SELECT victual_auth.current_principal()$$, 'VC001', 'after ROLLBACK TO, there is still no context');
SELECT pg_temp.throws($$SELECT victual_auth.establish_session(12)$$, 'VC003', 'establishing inside a PL/pgSQL exception block (a subtransaction) is refused');
\set ON_ERROR_STOP off
SELECT victual_auth.establish_session(11);
\set ON_ERROR_STOP on
ROLLBACK TO SAVEPOINT a;
SELECT :'LAST_ERROR_SQLSTATE' = 'VC003' AS still_refused \gset
SELECT pg_temp.ok(:'still_refused', 'ROLLBACK TO keeps savepoint a open, and establishing is still refused there');
RELEASE SAVEPOINT a;
SELECT victual_auth.establish_session(11);
SELECT pg_temp.ok(pg_temp.actor() = 'user_session:1', 'after RELEASE, established at the top level');
SAVEPOINT b;
SELECT pg_temp.throws($$DELETE FROM victual_auth.principal_context$$, '42501', 'the login role cannot delete the context');
SELECT pg_temp.throws($$UPDATE victual_auth.principal_context SET user_id = 2$$, '42501', 'the login role cannot update the context');
SELECT pg_temp.throws($$INSERT INTO victual_auth.principal_context (xact_id, backend_pid, principal_type, user_id, credential_id, ceiling_kind, read_only)
	VALUES (pg_current_xact_id(), pg_backend_pid(), 'user_session', 2, 12, 'none', false)$$, '42501', 'the login role cannot insert a context row');
SELECT pg_temp.throws($$SELECT victual_auth.record('user_session', 2, NULL, 12, NULL, false)$$, '42501', 'the internal record() is not executable by the login role');
\set ON_ERROR_STOP off
SELECT 1/0;
\set ON_ERROR_STOP on
ROLLBACK TO SAVEPOINT b;
SELECT pg_temp.ok(pg_temp.actor() = 'user_session:1', 'rollback to a savepoint taken after establishment keeps the actor');
SELECT pg_temp.throws($$SELECT victual_auth.establish_session(12)$$, 'VC002', 'and opens no window: a new assignment is still refused');
SAVEPOINT c;
RELEASE SAVEPOINT c;
SELECT pg_temp.throws($$SELECT victual_auth.establish_session(12)$$, 'VC002', 'nor after RELEASE');
COMMIT;

\echo '# requirement 2: temporary-table shadowing'
BEGIN;
CREATE TEMP TABLE principal_context (xact_id XID8, backend_pid INT, principal_type TEXT, user_id INT, service_account_id INT,
	credential_id INT, ceiling_kind TEXT, ceiling TEXT[], read_only BOOLEAN, established_at TIMESTAMPTZ) ON COMMIT DROP;
INSERT INTO principal_context VALUES (pg_current_xact_id(), pg_backend_pid(), 'user_session', 1, NULL, 11, 'none', NULL, false, now());
SELECT pg_temp.throws($$SELECT victual_auth.current_principal()$$, 'VC001', 'a forged temp principal_context before establishment is not read');
CREATE TEMP TABLE user_leaves (user_id INT, leaf TEXT) ON COMMIT DROP;
INSERT INTO user_leaves VALUES (2, 'NOTES_CREATE'), (2, 'PRICES_VIEW');
CREATE TEMP TABLE users (id INT, enabled BOOLEAN) ON COMMIT DROP;
INSERT INTO users VALUES (3, true);
CREATE TEMP TABLE sessions (id INT, user_id INT, expires TIMESTAMPTZ) ON COMMIT DROP;
INSERT INTO sessions VALUES (99, 1, now() + interval '1 day');
SELECT pg_temp.throws($$SELECT victual_auth.establish_session(99)$$, 'VC004', 'a forged temp session row is not used to establish');
SELECT pg_temp.throws($$SELECT victual_auth.establish_session(13)$$, 'VC004', 'a temp users row cannot enable a disabled user');
SELECT victual_auth.establish_session(12);
SELECT pg_temp.ok(pg_temp.actor() = 'user_session:2', 'user 2 established with the shadows in place');
SELECT pg_temp.ok(NOT victual_auth.holds('NOTES_CREATE'), 'a temp user_leaves table does not grant NOTES_CREATE');
SELECT pg_temp.ok(NOT victual_auth.holds('PRICES_VIEW'), 'nor PRICES_VIEW');
SELECT pg_temp.throws($$SELECT public.add_note('shadowed')$$, '42501', 'the domain write is refused');
INSERT INTO principal_context VALUES (pg_current_xact_id(), pg_backend_pid(), 'user_session', 1, NULL, 11, 'none', NULL, false, now());
SELECT pg_temp.ok(pg_temp.actor() = 'user_session:2', 'a forged temp principal_context after establishment is not read');
-- The attacker owns its temporary table and can grant it to the function owner.
GRANT SELECT ON pg_temp.user_leaves TO :"r_auth";
SELECT pg_temp.ok(public.unsafe_holds(2, 'PRICES_VIEW'), 'control: an unqualified function without search_path IS shadowed, so the probe can fail');
COMMIT;

\echo '# requirement 1: custom settings do not change the actor'
BEGIN;
SELECT victual_auth.establish_session(12);
SELECT FROM set_config('victual.user_id', '1', true);
SET LOCAL victual.principal_type = 'service';
SET LOCAL search_path = pg_temp, public;
SELECT pg_temp.ok(pg_temp.actor() = 'user_session:2', 'victual.user_id, a custom principal setting and a hostile search_path change nothing');
SELECT pg_temp.ok(NOT victual_auth.holds('NOTES_CREATE'), 'and grant nothing');
COMMIT;

\echo '# requirement 9: nothing carries over between transactions on one connection'
BEGIN;
SELECT victual_auth.establish_session(11);
COMMIT;
SELECT pg_temp.throws($$SELECT victual_auth.current_principal()$$, 'VC001', 'the committed context is not visible to the next transaction');
BEGIN;
SELECT victual_auth.establish_session(11);
ROLLBACK;
SELECT pg_temp.throws($$SELECT victual_auth.current_principal()$$, 'VC001', 'nor is a rolled-back one');
BEGIN READ ONLY;
SELECT pg_temp.throws($$SELECT victual_auth.establish_session(11)$$, '25006', 'a read-only transaction cannot establish (documented constraint)');
ROLLBACK;

\echo '# requirement 10: credential restrictions'
BEGIN;
SELECT victual_auth.establish_api_key(21);
SELECT pg_temp.ok(victual_auth.holds('NOTES_READ') AND NOT victual_auth.holds('NOTES_CREATE') AND NOT victual_auth.holds('PRICES_VIEW'),
	'key 21 (user 1, scoped NOTES_READ) holds NOTES_READ only: read path');
SELECT pg_temp.throws($$SELECT public.add_note('k21')$$, '42501', 'key 21 cannot write: write path');
SELECT pg_temp.throws($$SELECT victual_auth.establish_session(11)$$, 'VC002', 'widening key 21 to user 1''s session is refused');
SELECT pg_temp.throws($$SELECT victual_auth.establish_service(41)$$, 'VC002', 'changing the principal type to service is refused');
SELECT pg_temp.throws($$SELECT victual_auth.establish_api_key(23)$$, 'VC002', 'swapping to another key of the same user is refused');
COMMIT;
BEGIN;
SELECT victual_auth.establish_api_key(22);
SELECT pg_temp.ok(victual_auth.holds('NOTES_CREATE') AND NOT victual_auth.holds('NOTES_READ'), 'key 22 (same user, scoped NOTES_CREATE) holds NOTES_CREATE only: read path');
SELECT pg_temp.ok(public.add_note('k22') IS NOT NULL, 'key 22 can write: write path');
COMMIT;
BEGIN;
SELECT victual_auth.establish_api_key(23);
SELECT pg_temp.ok(victual_auth.holds('NOTES_CREATE'), 'key 23 (unscoped) holds the owner''s leaves');
SELECT pg_temp.throws($$SELECT public.add_note('k23')$$, '42501', 'but key 23 is read-only, so the write is refused');
COMMIT;
BEGIN;
SELECT victual_auth.establish_api_key(24);
SELECT pg_temp.ok(NOT victual_auth.holds('NOTES_CREATE'), 'key 24 lists a leaf its owner lacks: the intersection holds nothing extra');
COMMIT;
BEGIN;
SELECT victual_auth.establish_service(41);
SELECT pg_temp.ok(pg_temp.actor() = 'service:svc7', 'service credential 41 establishes service account 7 with no acting user');
SELECT pg_temp.ok(victual_auth.holds('NOTES_CREATE') AND NOT victual_auth.holds('PRICES_VIEW') AND NOT victual_auth.holds('ADMIN'),
	'it holds its package version''s leaves, not those of user 1 who could have provisioned it');
SELECT public.add_note('svc') AS svc_note \gset
SELECT pg_temp.ok((SELECT by_user IS NULL AND by_service_account = 7 FROM public.notes WHERE id = :svc_note), 'its write is attributed to the service account');
SELECT pg_temp.throws($$SELECT victual_auth.establish_session(11)$$, 'VC002', 'it cannot be turned into a delegated principal');
COMMIT;

\echo '# host-bug defence: the entry points validate the credential reference'
SELECT pg_temp.throws($$SELECT victual_auth.establish_session(13)$$, 'VC004', 'a disabled user''s session is refused');
SELECT pg_temp.throws($$SELECT victual_auth.establish_session(14)$$, 'VC004', 'an expired session is refused');
SELECT pg_temp.throws($$SELECT victual_auth.establish_api_key(25)$$, 'VC004', 'an expired key is refused');
SELECT pg_temp.throws($$SELECT victual_auth.establish_service(42)$$, 'VC004', 'a revoked service credential is refused');

\echo '# requirements 4 and 5: privileges'
SELECT pg_temp.throws($$INSERT INTO public.notes (body) VALUES ('direct')$$, '42501', 'no direct write to a table under controlled operations');
SELECT pg_temp.ok(NOT has_schema_privilege(:'r_app', s, 'CREATE'), 'the login role cannot CREATE in ' || s) FROM unnest(ARRAY['public', 'victual_auth']) s;
SELECT pg_temp.ok(NOT has_schema_privilege(r, s, 'CREATE'), r || ' cannot CREATE in ' || s)
FROM unnest(ARRAY[:'r_auth', :'r_stock']) r, unnest(ARRAY['public', 'victual_auth']) s;
SELECT pg_temp.ok(NOT EXISTS (SELECT 1 FROM pg_proc p, aclexplode(COALESCE(p.proacl, acldefault('f', p.proowner))) a
	WHERE p.pronamespace IN ('public'::regnamespace, 'victual_auth'::regnamespace) AND a.grantee = 0 AND a.privilege_type = 'EXECUTE'),
	'no function in public or victual_auth is executable by PUBLIC');
SELECT pg_temp.ok(p.prosecdef AND p.proconfig @> ARRAY['search_path=pg_catalog, pg_temp'], p.oid::regprocedure::TEXT || ' is SECURITY DEFINER with search_path pg_catalog, pg_temp')
FROM pg_proc p WHERE p.pronamespace = 'victual_auth'::regnamespace OR p.oid = 'public.add_note(text)'::regprocedure;
SELECT pg_temp.ok(NOT r.rolcanlogin AND NOT r.rolinherit AND NOT r.rolsuper AND NOT r.rolbypassrls AND NOT r.rolcreaterole, r.rolname || ' is NOLOGIN, NOINHERIT, no special attribute')
FROM pg_roles r WHERE r.rolname IN (:'r_auth', :'r_stock');
SELECT pg_temp.ok(NOT EXISTS (SELECT 1 FROM pg_auth_members m JOIN pg_roles r ON r.oid = m.member WHERE r.rolname IN (:'r_auth', :'r_stock')),
	'the owner roles are members of no role');
SELECT pg_temp.ok(NOT EXISTS (SELECT 1 FROM pg_auth_members m JOIN pg_roles r ON r.oid = m.member WHERE r.rolname = :'r_app'),
	'the application login is a member of no role');
SELECT pg_temp.ok(NOT pg_has_role(:'r_app', o, 'USAGE') AND NOT pg_has_role(:'r_app', o, 'MEMBER'), 'the login role cannot reach ' || o)
FROM unnest(ARRAY[:'r_auth', :'r_stock']) o;
SELECT pg_temp.ok(NOT has_table_privilege(:'r_stock', 'victual_auth.principal_context', 'SELECT,INSERT,UPDATE,DELETE'), 'the stock owner cannot touch the context table');
SELECT pg_temp.ok(NOT has_table_privilege(:'r_stock', t, 'SELECT'), 'the stock owner cannot read ' || t)
FROM unnest(ARRAY['public.users', 'public.api_keys', 'public.sessions']) t;
SELECT pg_temp.ok(NOT has_function_privilege(:'r_stock', 'victual_auth.establish_session(integer)', 'EXECUTE'), 'the stock owner cannot establish a principal');
SELECT pg_temp.ok(NOT has_table_privilege(:'r_auth', 'public.notes', 'INSERT,UPDATE,DELETE'), 'the auth owner cannot write the stock table');
SELECT pg_temp.ok(
	(SELECT array_agg(c.oid::regclass::TEXT || ':' || a.privilege_type ORDER BY c.oid::regclass::TEXT || ':' || a.privilege_type)
	 FROM pg_class c, aclexplode(c.relacl) a WHERE a.grantee = :'r_stock'::regrole) = ARRAY['notes:INSERT', 'notes:SELECT'],
	'the stock owner''s table privileges are exactly INSERT and SELECT on notes');
SELECT pg_temp.ok(
	(SELECT array_agg(c.oid::regclass::TEXT || ':' || a.privilege_type ORDER BY c.oid::regclass::TEXT || ':' || a.privilege_type)
	 FROM pg_class c, aclexplode(c.relacl) a WHERE a.grantee = :'r_auth'::regrole AND a.privilege_type <> 'SELECT')
	= ARRAY['victual_auth.principal_context:DELETE', 'victual_auth.principal_context:INSERT'],
	'the auth owner writes nothing but the context table');

\echo '# done'
SELECT nextval('pg_temp.probe_no') - 1 AS probes_passed \gset
\echo 'probes passed:' :probes_passed
