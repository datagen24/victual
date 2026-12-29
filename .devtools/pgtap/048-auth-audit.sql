-- migrations/0327.pgsql.php, guard_auth_audit() and victual_auth.purge_auth_audit()
-- (plan 47 piece 2, ADR-0067 decision 8): what a row of the authentication audit has to say, that
-- nobody changes one, and who may delete one and when.

BEGIN;

SELECT plan(38);

CREATE FUNCTION pg_temp.used(p_token TEXT, p_age INTERVAL DEFAULT '0') RETURNS VOID LANGUAGE sql AS $$
	INSERT INTO victual_auth.auth_audit (occurred_at, event, user_id, issuer, subject, exchanger, attribution_source, token_id)
	VALUES (now() - p_age, 'token_exchange_used', 1, 'https://id.test', 'subject', 'victual-mcp', 'azp', p_token)
$$;
CREATE FUNCTION pg_temp.row_with(p_columns TEXT, p_values TEXT) RETURNS TEXT LANGUAGE sql AS $$
	SELECT format('INSERT INTO victual_auth.auth_audit (issuer, subject, %s) VALUES (''https://id.test'', ''subject'', %s)', p_columns, p_values)
$$;

-- What a row has to say -----------------------------------------------------------------------------

SELECT lives_ok(pg_temp.row_with('event, user_id', $$'provider_login', 1$$), 'row: a login');
SELECT lives_ok(pg_temp.row_with('event, reason, remote_address', $$'provider_login_refused', 'not_linked', '2001:db8::1'$$), 'row: a refusal that resolved to nobody');
SELECT lives_ok(pg_temp.row_with('event, user_id, actor_user_id', $$'link', 1, 2$$), 'row: a link another user made');
SELECT lives_ok(pg_temp.row_with('event, user_id, actor_user_id', $$'unlink', 1, 1$$), 'row: an unlink');
SELECT lives_ok($$SELECT pg_temp.used('used-1')$$, 'row: a token''s first use');

SELECT throws_ok(pg_temp.row_with('event, user_id', $$'login', 1$$), '23514', NULL, 'row: another event is refused');
SELECT throws_ok(pg_temp.row_with('event', $$'provider_login'$$), '23514', NULL, 'row: only a refusal may name no user');
SELECT throws_ok(pg_temp.row_with('event, user_id, actor_user_id', $$'provider_login', 1, 2$$), '23514', NULL, 'row: only a link or an unlink has an actor');
SELECT throws_ok(pg_temp.row_with('event, user_id, reason', $$'provider_login', 1, 'x'$$), '23514', NULL, 'row: only a refusal has a reason');
SELECT throws_ok(pg_temp.row_with('event', $$'provider_login_refused'$$), '23514', NULL, 'row: a refusal has one');
SELECT throws_ok(pg_temp.row_with('event, user_id, exchanger, attribution_source, token_id', $$'token_exchange_used', 1, 'x', 'guess', 't'$$), '23514', NULL, 'row: an exchanger is attributed by act or azp');
SELECT throws_ok(pg_temp.row_with('event, user_id, exchanger', $$'provider_login', 1, 'x'$$), '23514', NULL, 'row: an exchanger says where it was read');
SELECT throws_ok(pg_temp.row_with('event, user_id, exchanger, attribution_source', $$'token_exchange_used', 1, 'x', 'azp'$$), '23514', NULL, 'row: a token''s use names the token');
SELECT throws_ok(pg_temp.row_with('event, user_id, token_id', $$'token_exchange_used', 1, 't'$$), '23514', NULL, 'row: and who exchanged it');
SELECT throws_ok($$SELECT pg_temp.used('used-1')$$, '23505', NULL, 'row: one token has one row');

-- Append-only, whoever asks -------------------------------------------------------------------------

SELECT pg_temp.used('old', '366 days') \g /dev/null
SELECT pg_temp.used('young', '364 days') \g /dev/null

SELECT throws_ok($$UPDATE victual_auth.auth_audit SET subject = 'other' WHERE token_id = 'old'$$, '42501', NULL, 'guard: no row is changed, an old one included');
SELECT throws_ok($$DELETE FROM victual_auth.auth_audit WHERE token_id = 'young'$$, '42501', NULL, 'guard: a row younger than 365 days is not deleted');
SELECT lives_ok($$DELETE FROM victual_auth.auth_audit WHERE token_id = 'old'$$, 'guard: an older one may be');

-- The purge -----------------------------------------------------------------------------------------

SELECT pg_temp.used('old', '366 days') \g /dev/null
SELECT pg_temp.used('month', '31 days') \g /dev/null
SELECT is(victual_auth.purge_auth_audit(365), 1::BIGINT, 'purge: deletes the rows past the period and counts them');
SELECT set_eq($$SELECT token_id FROM victual_auth.auth_audit WHERE token_id IS NOT NULL$$, ARRAY['used-1', 'young', 'month'], 'purge: keeps the rest');
SELECT is(victual_auth.purge_auth_audit(365), 0::BIGINT, 'purge: a second run finds nothing');
SELECT is(victual_auth.purge_auth_audit(30), 2::BIGINT, 'purge: a shorter period deletes more');
SELECT pg_temp.used('month', '31 days') \g /dev/null
SELECT throws_ok($$DELETE FROM victual_auth.auth_audit WHERE token_id = 'month'$$, '42501', NULL, 'purge: its period does not outlast the call');
SELECT throws_ok('SELECT victual_auth.purge_auth_audit(0)', '22023', NULL, 'purge: no period would empty the table');
SELECT throws_ok('SELECT victual_auth.purge_auth_audit(NULL)', '22023', NULL, 'purge: nor would a missing one');

-- The application's login ---------------------------------------------------------------------------

SET LOCAL ROLE :"app_login";
SELECT lives_ok(pg_temp.row_with('event, user_id', $$'provider_login', 1$$), 'application: may add a row');
SELECT lives_ok('SELECT * FROM victual_auth.auth_audit', 'application: may read them');
SELECT throws_ok(pg_temp.row_with('event, user_id, occurred_at', $$'provider_login', 1, now() - interval '2 years'$$), '42501', NULL, 'application: cannot choose the time of one');
SELECT throws_ok(replace(pg_temp.row_with('event, user_id, id', $$'provider_login', 1, 1$$), ' VALUES ', ' OVERRIDING SYSTEM VALUE VALUES '), '42501', NULL, 'application: nor its id');
SELECT throws_ok($$UPDATE victual_auth.auth_audit SET subject = 'other'$$, '42501', 'permission denied for table auth_audit', 'application: cannot change one');
SELECT throws_ok('DELETE FROM victual_auth.auth_audit', '42501', 'permission denied for table auth_audit', 'application: cannot delete one');
SELECT throws_ok('TRUNCATE victual_auth.auth_audit', '42501', NULL, 'application: cannot empty the table');
SELECT throws_ok('SELECT victual_auth.purge_auth_audit(365)', '42501', NULL, 'application: cannot run the purge');
SELECT throws_ok('ALTER TABLE victual_auth.auth_audit DISABLE TRIGGER guard_auth_audit', '42501', NULL, 'application: cannot turn the guard off');
SELECT throws_ok($$SET LOCAL session_replication_role = 'replica'$$, '42501', NULL, 'application: cannot skip the triggers');
RESET ROLE;

-- The permission ------------------------------------------------------------------------------------

SELECT is((SELECT p.name FROM permission_hierarchy c JOIN permission_hierarchy p ON p.id = c.parent WHERE c.name = 'AUTH_AUDIT_VIEW'), 'USERS_READ', 'permission: AUTH_AUDIT_VIEW is a child of USERS_READ');
SELECT is((SELECT count(*)::INTEGER FROM permission_hierarchy WHERE name = 'AUTH_AUDIT_VIEW'), 1, 'permission: once');
SELECT is_empty($$SELECT 1 FROM permission_hierarchy c JOIN permission_hierarchy p ON p.id = c.parent WHERE p.name = 'AUTH_AUDIT_VIEW'$$, 'permission: it is a leaf');

SELECT * FROM finish();
ROLLBACK;
