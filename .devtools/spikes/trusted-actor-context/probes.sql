-- Spike probes, run as the application LOGIN role (<pfx>app), never as a superuser.
--
--   psql -v ON_ERROR_STOP=1 -f probes.sql   (connected as the bound application login role)
--
-- Needs psql 16 or later, for \bind. Role names come from victual_auth.role_binding.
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
SELECT max(role_name) FILTER (WHERE purpose = 'app') AS r_app,
       max(role_name) FILTER (WHERE purpose = 'migrate') AS r_migrate,
       max(role_name) FILTER (WHERE purpose = 'auth_owner') AS r_auth,
       max(role_name) FILTER (WHERE purpose = 'stock_owner') AS r_stock,
       max(role_name) FILTER (WHERE purpose = 'labels_owner') AS r_labels,
       max(role_name) FILTER (WHERE purpose = 'events_owner') AS r_events,
       array_agg(role_name ORDER BY purpose) FILTER (WHERE purpose LIKE '%\_owner') AS r_owners
FROM victual_auth.role_binding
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
	SELECT p.principal_type || ':' || COALESCE(p.user_id::TEXT, 'svc' || p.service_account_id, 'key' || p.credential_id)
	FROM victual_auth.current_principal() p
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

\echo '# joint prologue with ADR-0062: one bound-parameter SELECT right after BEGIN'
\set rid 'req-0123456789abcdef'
\set app 'victual/req-0123456789abcdef'
BEGIN;
SELECT set_config('victual.request_id', $1, true) AS request_id, set_config('application_name', $2, true) AS application_name,
       victual_auth.establish_session($3) AS principal \bind :rid :app 11 \g /dev/null
SELECT pg_temp.ok(current_setting('victual.request_id') = :'rid' AND current_setting('application_name') = :'app',
	'the one statement set ADR-0062''s request_id and application_name');
SELECT pg_temp.ok(pg_temp.actor() = 'user_session:1', 'and established session 11''s principal');
SAVEPOINT s;
SELECT set_config('victual.request_id', 'inner', true) \g /dev/null
ROLLBACK TO SAVEPOINT s;
SELECT pg_temp.ok(current_setting('victual.request_id') = :'rid' AND pg_temp.actor() = 'user_session:1',
	'ROLLBACK TO a later savepoint keeps both the settings and the principal');
SELECT pg_temp.throws($$SELECT victual_auth.establish_session(12)$$, 'VC002', 'a second establishment after the joint prologue is refused');
COMMIT;
BEGIN;
SELECT victual_auth.establish_api_key($3) AS principal, set_config('application_name', $2, true) AS application_name,
       set_config('victual.request_id', $1, true) AS request_id \bind :rid :app 22 \g /dev/null
SELECT pg_temp.ok(current_setting('victual.request_id') = :'rid' AND pg_temp.actor() = 'user_api_key:1'
	AND victual_auth.holds('NOTES_CREATE') AND NOT victual_auth.holds('NOTES_READ'),
	'the order inside the statement does not matter: establishment first gives the same result');
COMMIT;
BEGIN;
\set ON_ERROR_STOP off
SELECT set_config('victual.request_id', $1, true) AS request_id, set_config('application_name', $2, true) AS application_name,
       victual_auth.establish_session($3) AS principal \bind :rid :app 14 \g /dev/null
\set joint_failed :LAST_ERROR_SQLSTATE
SELECT 1;
\set after_failed :LAST_ERROR_SQLSTATE
\set ON_ERROR_STOP on
ROLLBACK;
SELECT pg_temp.ok(:'joint_failed' = 'VC004', 'a joint prologue naming an expired session fails as a whole [' || :'joint_failed' || ']');
SELECT pg_temp.ok(:'after_failed' = '25P02', 'and the transaction is aborted, so the request cannot continue without a principal [' || :'after_failed' || ']');
SELECT pg_temp.ok(coalesce(current_setting('victual.request_id', true), '') = '', 'nothing of the failed prologue survives the rollback');

\echo '# decision 2: the special-purpose key principal, package version 0'
BEGIN;
SELECT victual_auth.establish_special_key(26);
SELECT pg_temp.ok(pg_temp.actor() = 'special_key:key26', 'label-renderer key 26 establishes a special_key principal with no acting user');
SELECT pg_temp.ok((SELECT user_id IS NULL AND service_account_id IS NULL AND credential_id = 26 AND ceiling_kind = 'leaves'
	FROM victual_auth.current_principal()), 'the row names the key and no user or service account');
SELECT pg_temp.ok(victual_auth.holds('LABEL_ARTIFACTS_ATTACH') AND victual_auth.holds('LABEL_RENDER_REQUESTS_READ'),
	'it holds its key type''s package version 0');
SELECT pg_temp.ok(NOT victual_auth.holds('ADMIN') AND NOT victual_auth.holds('NOTES_CREATE') AND NOT victual_auth.holds('PRICES_VIEW'),
	'and none of its owner''s leaves (user 1 holds ADMIN, NOTES_CREATE, PRICES_VIEW), nor version 1''s ADMIN');
SELECT public.attach_render_artifact(5, 'png') AS artifact \gset
SELECT pg_temp.ok((SELECT by_credential = 26 FROM public.label_artifacts WHERE id = :artifact), 'it attaches an artifact, attributed to the key');
SELECT pg_temp.throws($$SELECT public.add_note('renderer')$$, '42501', 'it cannot write outside its package');
SELECT pg_temp.throws($$SELECT victual_auth.establish_session(11)$$, 'VC002', 'it cannot be replaced by a session');
SELECT pg_temp.throws($$SELECT victual_auth.establish_special_key(26)$$, 'VC002', 'nor established twice');
COMMIT;
BEGIN;
SELECT victual_auth.establish_session(11);
SELECT pg_temp.throws($$SELECT victual_auth.establish_special_key(26)$$, 'VC002', 'a session cannot be replaced by a special key');
COMMIT;
SELECT pg_temp.throws($$SELECT victual_auth.establish_special_key(27)$$, 'VC004', 'an expired special key is refused');
SELECT pg_temp.throws($$SELECT victual_auth.establish_special_key(28)$$, 'VC004', 'a key type with no package version 0 is refused');
SELECT pg_temp.throws($$SELECT victual_auth.establish_special_key(21)$$, 'VC004', 'a user-issued key is refused by the special-key entry point');
SELECT pg_temp.throws($$SELECT victual_auth.establish_special_key(99)$$, 'VC004', 'a missing key is refused');
SELECT pg_temp.throws($$SELECT victual_auth.establish_api_key(26)$$, 'VC004',
	'a special key is refused by establish_api_key, so it cannot take its owner''s leaves (spike choice)');

\echo '# decision 6: record_integration_event and the events owner'
BEGIN;
SELECT victual_auth.establish_special_key(26);
SELECT public.attach_render_artifact(6, 'png') AS artifact \gset
COMMIT;
SELECT pg_temp.ok((SELECT recorded_for_area = 'labels' AND seen_current_user = :'r_events' FROM victual_events.outbox
	WHERE event_type = 'labels.artifact_attached' AND payload->>'artifact' = :'artifact'),
	'a labels operation records its own event through the labels entry point, written as ' || :'r_events');
SELECT public.stock_flawed($$SELECT victual_events.record_stock_event('stock.note_added', 1, '{}')$$);
SELECT pg_temp.ok(EXISTS (SELECT 1 FROM victual_events.outbox WHERE event_type = 'stock.note_added' AND recorded_for_area = 'stock'),
	'the stock owner records a stock event through the stock entry point');
SELECT pg_temp.throws($$SELECT public.stock_flawed($q$SELECT victual_events.record_stock_event('labels.artifact_attached', 1, '{}')$q$)$$,
	'42501', 'per-area entry point: the stock owner cannot record a labels event');
SELECT pg_temp.throws($$SELECT public.stock_flawed($q$SELECT victual_events.record_labels_event('labels.artifact_attached', 1, '{}')$q$)$$,
	'42501', 'nor call the labels entry point');
SELECT pg_temp.throws($$SELECT public.stock_flawed($q$SELECT victual_events.append('labels', 'labels.artifact_attached', 1, '{}')$q$)$$,
	'42501', 'nor the internal append()');
SELECT pg_temp.throws($$SELECT public.stock_flawed($q$INSERT INTO victual_events.outbox (event_type, version, payload, recorded_for_area,
	seen_current_user, seen_session_user) VALUES ('labels.artifact_attached', 1, '{}', 'labels', 'x', 'x')$q$)$$,
	'42501', 'nor write the outbox directly');
SELECT pg_temp.throws($$SELECT public.stock_flawed($q$SELECT victual_events.record_stock_event('stock.note_added', NULL, '{}')$q$)$$,
	'22023', 'an event without a version is refused');
SELECT pg_temp.throws($$SELECT public.stock_flawed($q$SELECT victual_events.record_stock_event('stock.note_added', 2, '{}')$q$)$$,
	'22023', 'an unregistered version is refused');
SELECT pg_temp.throws($$SELECT public.stock_flawed($q$SELECT victual_events.record_stock_event('stock.unknown', 1, '{}')$q$)$$,
	'22023', 'an unregistered event type is refused');
SELECT pg_temp.throws($$SELECT victual_events.record_stock_event('stock.note_added', 1, '{}')$$, '42501',
	'the login role cannot call an event entry point');
SELECT pg_temp.throws($$SELECT public.stock_flawed($q$SELECT victual_events.record_integration_event('stock.note_added', NULL, '{}')$q$)$$,
	'22023', 'the single entry point as written also refuses an event without a version');
SELECT public.stock_flawed($$SELECT victual_events.record_integration_event('labels.artifact_attached', 1, '{"forged": true}')$$);
SELECT pg_temp.ok((SELECT seen_current_user = :'r_events' AND seen_session_user = :'r_app' FROM victual_events.outbox
	WHERE payload->>'forged' = 'true'),
	'GAP: the single entry point as written accepted a labels event from the stock owner; inside it current_user is '
	|| :'r_events' || ' and session_user ' || :'r_app' || ', and neither names the calling area');

\echo '# decisions 5 and 6: all seven owner roles'
SELECT pg_temp.ok(cardinality(:'r_owners'::NAME[]) = 7, 'seven owner roles are bound: ' || array_to_string(:'r_owners'::NAME[], ', '));
SELECT pg_temp.ok(NOT r.rolcanlogin AND NOT r.rolinherit AND NOT r.rolsuper AND NOT r.rolbypassrls AND NOT r.rolcreaterole,
	r.rolname || ' is NOLOGIN, NOINHERIT, no special attribute')
FROM pg_roles r WHERE r.rolname = ANY (:'r_owners'::NAME[]) ORDER BY r.rolname;
SELECT pg_temp.ok(NOT EXISTS (SELECT 1 FROM pg_auth_members m JOIN pg_roles r ON r.oid = m.member WHERE r.rolname = ANY (:'r_owners'::NAME[])),
	'no owner role is a member of any role');
SELECT pg_temp.ok(NOT pg_has_role(:'r_app', o, 'USAGE') AND NOT pg_has_role(:'r_app', o, 'MEMBER'), 'the login role cannot reach ' || o)
FROM unnest(:'r_owners'::NAME[]) o ORDER BY o;
SELECT pg_temp.ok(NOT has_schema_privilege(r, s, 'CREATE'), r || ' cannot CREATE in ' || s)
FROM unnest(:'r_owners'::NAME[] || :'r_app'::NAME) r, unnest(ARRAY['public', 'victual_auth', 'victual_events']) s ORDER BY r, s;
SELECT pg_temp.ok(NOT EXISTS (SELECT 1 FROM pg_proc p, aclexplode(COALESCE(p.proacl, acldefault('f', p.proowner))) a
	WHERE p.pronamespace = 'victual_events'::regnamespace AND a.grantee = 0 AND a.privilege_type = 'EXECUTE'),
	'no function in victual_events is executable by PUBLIC');
SELECT pg_temp.ok(p.prosecdef AND p.proconfig @> ARRAY['search_path=pg_catalog, pg_temp'],
	p.oid::regprocedure::TEXT || ' is SECURITY DEFINER with search_path pg_catalog, pg_temp')
FROM pg_proc p WHERE p.pronamespace = 'victual_events'::regnamespace
	OR p.oid IN ('public.attach_render_artifact(integer, text)'::regprocedure, 'public.stock_flawed(text)'::regprocedure)
ORDER BY p.oid::regprocedure::TEXT;
SELECT pg_temp.ok(COALESCE((SELECT array_agg(c.oid::regclass::TEXT || ':' || a.privilege_type ORDER BY c.oid::regclass::TEXT, a.privilege_type)
	 FROM pg_class c, aclexplode(c.relacl) a WHERE a.grantee = :'r_events'::regrole), '{}')
	= ARRAY['victual_events.event_types:SELECT', 'victual_events.outbox:INSERT'],
	'the events owner reads the registry and inserts into the outbox, and holds nothing else');
SELECT pg_temp.ok(COALESCE((SELECT array_agg(c.oid::regclass::TEXT || ':' || a.privilege_type ORDER BY c.oid::regclass::TEXT, a.privilege_type)
	 FROM pg_class c, aclexplode(c.relacl) a WHERE a.grantee = :'r_labels'::regrole), '{}')
	= ARRAY['label_artifacts:INSERT', 'label_artifacts:SELECT'],
	'the labels owner''s table privileges are exactly INSERT and SELECT on label_artifacts');
SELECT pg_temp.ok(NOT has_table_privilege(o, 'victual_events.outbox', 'INSERT,UPDATE,DELETE,TRUNCATE'), o || ' cannot write the outbox')
FROM unnest(:'r_owners'::NAME[]) o WHERE o <> :'r_events' ORDER BY o;
SELECT pg_temp.ok(NOT EXISTS (SELECT 1 FROM pg_class c, aclexplode(c.relacl) a, pg_roles r
	WHERE a.grantee = r.oid AND r.rolname = ANY (:'r_owners'::NAME[]) AND r.rolname NOT IN (:'r_auth', :'r_stock', :'r_labels', :'r_events')),
	'the access, household and catalog owners hold no table privilege yet: no unit of theirs exists in the spike');

\echo '# done'
SELECT nextval('pg_temp.probe_no') - 1 AS probes_passed \gset
\echo 'probes passed:' :probes_passed
