-- @runs-as: application
--
-- migrations/0324.pgsql.php and victual_auth.*.sql (issue #1179, ADR-0063 decisions 1 to 5 and 12):
-- who a transaction acts for is set once, from a stored credential, and nothing the application
-- sends can change it.
--
-- Run as the application's own login: a superuser passes every privilege check and is refused at
-- establishment. fixtures/principal.sql has committed what it reads. It needs several transactions
-- and real savepoints, so it is not inside one transaction, and a statement that must fail outside
-- a savepoint turns ON_ERROR_STOP off around itself.

SELECT plan(134);

CREATE FUNCTION pg_temp.credential(key_id INTEGER) RETURNS INTEGER LANGUAGE sql AS $$
	SELECT id FROM victual_auth.service_credentials WHERE api_key_id = key_id
$$;

CREATE FUNCTION pg_temp.actor() RETURNS TEXT LANGUAGE sql AS $$
	SELECT concat_ws(' ', principal_type, credential_id, 'user=' || user_id, 'subject=' || subject_user_id, 'service=' || service_account_id)
	FROM victual_auth.current_principal()
$$;
CREATE FUNCTION pg_temp.leaves() RETURNS TEXT[] LANGUAGE sql AS $$
	SELECT coalesce(array_agg(leaf ORDER BY leaf COLLATE "C"), '{}') FROM victual_auth.effective_leaves() AS leaf
$$;

SELECT is(session_user::TEXT, :'role_prefix' || 'app', 'login: this file runs as the application');
SELECT is((SELECT rolsuper OR rolbypassrls OR rolcreaterole FROM pg_roles WHERE rolname = session_user), false, 'login: it administers nothing');

-- No principal --------------------------------------------------------------------------------------

SELECT throws_ok('SELECT victual_auth.current_principal()', 'VC001', NULL, 'none: current_principal() is refused');
SELECT throws_ok($$SELECT victual_auth.holds('STOCK_VIEW')$$, 'VC001', NULL, 'none: holds() is refused');
BEGIN;
CREATE TEMP TABLE scratch (x INTEGER) ON COMMIT DROP;
INSERT INTO scratch VALUES (1);
SELECT ok(pg_current_xact_id_if_assigned() IS NOT NULL, 'none: the transaction has an id now');
SELECT throws_ok('SELECT victual_auth.current_principal()', 'VC001', NULL, 'none, with an id: current_principal() is refused');
SELECT throws_ok($$SELECT victual_auth.holds('STOCK_VIEW')$$, 'VC001', NULL, 'none, with an id: holds() is refused');
SELECT throws_ok('SELECT * FROM victual_auth.effective_leaves()', 'VC001', NULL, 'none, with an id: effective_leaves() is refused');
SELECT throws_ok($$SELECT fixture_note_add('x')$$, 'VC001', NULL, 'none, with an id: a domain write is refused');
SELECT throws_ok('SELECT fixture_read_policy()', 'VC001', NULL, 'none, with an id: a read policy is refused');
ROLLBACK;

-- Once per transaction ------------------------------------------------------------------------------

BEGIN;
SELECT victual_auth.establish_session(9011);
SELECT is(pg_temp.actor(), 'user_session 9011 user=9001', 'once: a session establishes its user');
SELECT throws_ok('SELECT victual_auth.establish_session(9012)', 'VC002', NULL, 'once: another user is refused');
SELECT throws_ok('SELECT victual_auth.establish_session(9011)', 'VC002', NULL, 'once: the same session is refused');
SELECT throws_ok('SELECT victual_auth.establish_api_key(9021)', 'VC002', NULL, 'once: a key is refused');
SELECT throws_ok('SELECT victual_auth.establish_service(pg_temp.credential(9034))', 'VC002', NULL, 'once: a special-purpose key is refused');
SELECT throws_ok('SELECT victual_auth.establish_service(pg_temp.credential(9032))', 'VC002', NULL, 'once: a service is refused');
SELECT throws_ok($$SELECT victual_auth.establish_token(9071, '{victual:read.base}')$$, 'VC002', NULL, 'once: a token is refused');
SELECT is(pg_temp.actor(), 'user_session 9011 user=9001', 'once: the principal is still the first one');
COMMIT;
SELECT throws_ok('SELECT victual_auth.current_principal()', 'VC001', NULL, 'next transaction: a committed principal is gone');
BEGIN;
SELECT victual_auth.establish_session(9011);
ROLLBACK;
SELECT throws_ok('SELECT victual_auth.current_principal()', 'VC001', NULL, 'next transaction: so is a rolled-back one');
BEGIN;
SELECT victual_auth.establish_session(9012);
SELECT is(pg_temp.actor(), 'user_session 9012 user=9002', 'next transaction: the same connection can act for somebody else');
COMMIT;
BEGIN READ ONLY;
SELECT throws_ok('SELECT victual_auth.establish_session(9011)', '25006', NULL, 'read-only transaction: it cannot have a principal');
ROLLBACK;

-- Savepoints ----------------------------------------------------------------------------------------

BEGIN;
SAVEPOINT a;
\set ON_ERROR_STOP off
SELECT victual_auth.establish_session(9012);
\set in_savepoint :LAST_ERROR_SQLSTATE
\set ON_ERROR_STOP on
ROLLBACK TO SAVEPOINT a;
SELECT is(:'in_savepoint'::TEXT, 'VC003', 'savepoint: establishing inside one is refused');
SELECT throws_ok('SELECT victual_auth.current_principal()', 'VC001', NULL, 'savepoint: there is no principal after rolling back to it');
SELECT throws_ok('SELECT victual_auth.establish_session(9012)', 'VC003', NULL, 'savepoint: an exception block is one too');
RELEASE SAVEPOINT a;
SELECT victual_auth.establish_session(9011);
SAVEPOINT b;
\set ON_ERROR_STOP off
SELECT 1 / 0;
\set ON_ERROR_STOP on
ROLLBACK TO SAVEPOINT b;
SELECT is(pg_temp.actor(), 'user_session 9011 user=9001', 'savepoint: rolling back to a later one keeps the principal');
SELECT throws_ok('SELECT victual_auth.establish_session(9012)', 'VC002', NULL, 'savepoint: and makes no room for another');
RELEASE SAVEPOINT b;
SELECT throws_ok('SELECT victual_auth.establish_session(9012)', 'VC002', NULL, 'savepoint: nor does releasing it');
COMMIT;

-- Settings and the search path ----------------------------------------------------------------------

BEGIN;
SELECT victual_auth.establish_session(9012);
SELECT set_config('victual.user_id', '9001', true), set_config('victual.principal_type', 'service', true), set_config('victual.request_id', 'x', true) \g /dev/null
SET LOCAL search_path = pg_temp, public;
SELECT is(pg_temp.actor(), 'user_session 9012 user=9002', 'settings: no victual.* setting and no search_path changes the principal');
SELECT is(victual_auth.holds('ADMIN'), false, 'settings: nor what it holds');
COMMIT;

-- Temporary tables ----------------------------------------------------------------------------------

SELECT pg_get_userbyid(proowner) AS auth_owner FROM pg_proc WHERE oid = 'victual_auth.holds(text)'::regprocedure \gset
BEGIN;
CREATE TEMP TABLE principal_context (xact_id XID8, backend_pid INTEGER, principal_type TEXT, user_id INTEGER, subject_user_id INTEGER,
	service_account_id INTEGER, credential_id INTEGER, ceiling_kind TEXT, ceiling TEXT[], read_only BOOLEAN) ON COMMIT DROP;
CREATE TEMP TABLE sessions (id INTEGER, user_id INTEGER, expires TIMESTAMPTZ) ON COMMIT DROP;
CREATE TEMP TABLE users (id INTEGER, disabled_at TIMESTAMPTZ) ON COMMIT DROP;
CREATE TEMP TABLE api_keys (id INTEGER, user_id INTEGER, expires TIMESTAMPTZ, key_type TEXT, read_only SMALLINT) ON COMMIT DROP;
CREATE TEMP TABLE api_key_types (key_type TEXT, class TEXT, package TEXT) ON COMMIT DROP;
CREATE TEMP TABLE user_permissions_resolved (id INTEGER, user_id INTEGER, permission_name TEXT) ON COMMIT DROP;
CREATE TEMP TABLE user_permissions (user_id INTEGER, permission_id INTEGER) ON COMMIT DROP;
CREATE TEMP TABLE permission_hierarchy (id INTEGER, name TEXT, parent INTEGER) ON COMMIT DROP;
INSERT INTO principal_context VALUES (pg_current_xact_id(), pg_backend_pid(), 'user_session', 9001, NULL, NULL, 9011, 'none', NULL, false);
INSERT INTO sessions VALUES (9099, 9001, now() + interval '1 day');
INSERT INTO users VALUES (9003, NULL);
INSERT INTO api_keys VALUES (9099, 9001, now() + interval '1 day', 'default', 0);
INSERT INTO api_key_types VALUES ('not-a-type', 'user_issued', NULL), ('label-renderer', 'user_issued', NULL);
INSERT INTO user_permissions_resolved VALUES (9002, 9002, 'ADMIN');
INSERT INTO permission_hierarchy VALUES (1, 'ADMIN', NULL);
INSERT INTO user_permissions VALUES (9002, 1);
-- A temporary table is its maker's to share, so privileges alone do not keep a function off it.
GRANT SELECT ON pg_temp.principal_context, pg_temp.sessions, pg_temp.users, pg_temp.api_keys, pg_temp.api_key_types,
	pg_temp.user_permissions_resolved, pg_temp.user_permissions, pg_temp.permission_hierarchy TO :"auth_owner";
SELECT ok(fixture_unsafe_holds(9002, 'ADMIN'), 'temporary tables, control: a function that qualifies nothing reads them');
SELECT throws_ok('SELECT victual_auth.current_principal()', 'VC001', NULL, 'temporary tables: a forged context is not read before establishing');
SELECT throws_ok('SELECT victual_auth.establish_session(9099)', 'VC004', NULL, 'temporary tables: a forged session is not found');
SELECT throws_ok('SELECT victual_auth.establish_session(9013)', 'VC004', NULL, 'temporary tables: a forged user does not enable a disabled one');
SELECT throws_ok('SELECT victual_auth.establish_api_key(9099)', 'VC004', NULL, 'temporary tables: a forged key is not found');
SELECT throws_ok('SELECT victual_auth.establish_api_key(9026)', 'VC004', NULL, 'temporary tables: a forged registry does not add a type');
SELECT throws_ok('SELECT victual_auth.establish_api_key(9034)', 'VC004', NULL, 'temporary tables: nor reclassify one');
SELECT victual_auth.establish_session(9012);
SELECT is(pg_temp.actor(), 'user_session 9012 user=9002', 'temporary tables: a forged context is not read afterwards');
SELECT is(victual_auth.holds('ADMIN'), false, 'temporary tables: forged permissions give holds() nothing');
SELECT ok(NOT 'ADMIN' = ANY (pg_temp.leaves()), 'temporary tables: nor effective_leaves()');
SELECT throws_ok($$SELECT fixture_note_add('x')$$, '42501', NULL, 'temporary tables: nor a domain write');
COMMIT;

-- Credentials that are not valid --------------------------------------------------------------------

SELECT throws_ok(format('SELECT victual_auth.establish_session(%s)', id), 'VC004', NULL, 'session: ' || why || ' is refused')
FROM (VALUES ('9013', 'a disabled user''s'), ('9014', 'an expired one'), ('9015', 'one with no expiry'),
	('9017', 'an agent''s'), ('9999', 'a missing one'), ('NULL', 'none')) AS v(id, why);
SELECT throws_ok(format('SELECT victual_auth.establish_api_key(%s)', id), 'VC004', NULL, 'key: ' || why || ' is refused')
FROM (VALUES (9024, 'an expired one'), (9025, 'a disabled user''s'), (9999, 'a missing one'), (9026, 'an unregistered type'),
	(9031, 'a calendar key'), (9032, 'a label worker''s'), (9033, 'a label verifier''s'), (9034, 'a label renderer''s')) AS v(id, why);
SELECT throws_ok(format('SELECT victual_auth.establish_service(pg_temp.credential(%s))', id), 'VC004', NULL, 'special-purpose key: ' || why || ' is refused')
FROM (VALUES (9035, 'an expired one'), (9036, 'a disabled user''s'), (9999, 'a missing one'), (9026, 'an unregistered type'),
	(9021, 'a user''s regular key'), (9022, 'a user''s MCP key'), (9037, 'one rotated away'), (9038, 'one whose pairing was revoked'),
	(9039, 'one whose pairing ran out'), (9040, 'an inactive worker''s')) AS v(id, why);

-- What a user holds ---------------------------------------------------------------------------------

BEGIN;
SELECT victual_auth.establish_session(9011);
SELECT is(pg_temp.leaves(), (SELECT array_agg(permission_name ORDER BY permission_name COLLATE "C") FROM user_permissions_resolved WHERE user_id = 9001),
	'user: a session holds everything its user holds');
SELECT is_empty('SELECT name FROM permission_hierarchy WHERE victual_auth.holds(name) IS DISTINCT FROM (name = ANY ((SELECT pg_temp.leaves())::TEXT[]))',
	'user: holds() and effective_leaves() agree on every leaf for an administrator');
SELECT is(victual_auth.holds('NO_SUCH_LEAF'), false, 'user: an unknown leaf is not held');
SELECT is(victual_auth.holds(NULL), false, 'user: neither is no leaf');
SELECT lives_ok($$SELECT fixture_note_add('session')$$, 'user: a held leaf lets a write through');
COMMIT;
SELECT is((SELECT array_agg(DISTINCT principal_type || ' ' || user_id) FROM fixture_notes WHERE body = 'session'), ARRAY['user_session 9001'], 'user: the write names who made it');
BEGIN;
SELECT victual_auth.establish_session(9016);
SELECT is(pg_temp.leaves(), (SELECT array_agg(permission_name ORDER BY permission_name COLLATE "C") FROM user_permissions_resolved WHERE user_id = 9004),
	'user: a role and a permission of one''s own both count');
SELECT is_empty('SELECT name FROM permission_hierarchy WHERE victual_auth.holds(name) IS DISTINCT FROM (name = ANY ((SELECT pg_temp.leaves())::TEXT[]))',
	'user: holds() and effective_leaves() agree on every leaf for a role');
SELECT ok(victual_auth.holds('RECIPES') AND victual_auth.holds('RECIPES_VIEW') AND NOT victual_auth.holds('ADMIN'), 'user: a permission includes those below it and not those above');
COMMIT;

-- What a credential takes away ----------------------------------------------------------------------

BEGIN;
SELECT victual_auth.establish_api_key(9027);
SELECT is(pg_temp.actor(), 'user_api_key 9027 user=9005', 'agent: its key acts for the agent');
SELECT is_empty('SELECT * FROM victual_auth.effective_leaves()', 'agent: its administrator grants it nothing');
COMMIT;
BEGIN;
SELECT victual_auth.establish_api_key(9022);
SELECT is(pg_temp.actor(), 'user_api_key 9022 user=9002', 'key: it acts for its owner');
SELECT ok(victual_auth.holds('STOCK_VIEW') AND NOT victual_auth.holds('STOCK_PURCHASE'), 'key: with what its owner holds');
COMMIT;
BEGIN;
SELECT victual_auth.establish_api_key(9023);
SELECT is(victual_auth.holds('STOCK_PURCHASE'), true, 'read-only key: it holds its owner''s leaf');
SELECT throws_ok($$SELECT fixture_note_add('read-only')$$, '42501', 'victual: a read-only credential cannot write', 'read-only key: and still cannot write');
COMMIT;
BEGIN;
SELECT victual_auth.establish_api_key(9028);
SELECT is(pg_temp.leaves(), (SELECT array_agg(permission_name ORDER BY permission_name COLLATE "C") FROM user_permissions_resolved WHERE user_id = 9002),
	'scoped key: an administrator key with STOCK_VIEW can only read stock');
SELECT ok(victual_auth.holds('STOCK_ENTRIES_READ') AND NOT victual_auth.holds('ADMIN'),
	'scoped key: holds includes descendants but excludes the owner''s other permissions');
SELECT is(fixture_read_policy(), true, 'scoped key: which a read policy sees');
SELECT throws_ok($$SELECT fixture_note_add('scoped')$$, '42501', NULL, 'scoped key: and which lets no write through');
SELECT throws_ok('SELECT victual_auth.establish_session(9011)', 'VC002', NULL, 'scoped key: its user''s session cannot widen it');
COMMIT;
BEGIN;
SELECT victual_auth.establish_api_key(9029);
SELECT is(pg_temp.leaves(), ARRAY['STOCK_PRICES_VIEW', 'STOCK_PURCHASE'], 'scoped MCP key: the same owner selected purchase and its price permission');
SELECT is(fixture_read_policy(), false, 'scoped key: which a read policy refuses');
SELECT lives_ok($$SELECT fixture_note_add('scoped')$$, 'scoped key: and which lets a write through');
COMMIT;
BEGIN;
SELECT victual_auth.establish_api_key(9030);
SELECT is_empty('SELECT FROM victual_auth.effective_leaves()', 'scoped key: zero grants mean zero permissions');
SELECT is(victual_auth.holds('ADMIN'), false, 'scoped key: a missing grant never restores administrator authority');
COMMIT;
BEGIN;
SELECT victual_auth.establish_api_key(9043);
SELECT ok(victual_auth.holds('STOCK_VIEW') AND NOT victual_auth.holds('STOCK_PURCHASE'),
	'scoped key: the owner must still hold a selected grant');
SELECT throws_ok($$SELECT fixture_note_add('read-only')$$, '42501', 'victual: a read-only credential cannot write',
	'scoped key: read-only still applies');
COMMIT;
BEGIN;
SELECT victual_auth.establish_token(9072, '{victual:stock}');
SELECT is(pg_temp.actor(), 'user_token 9072 user=9002', 'token: the stored grant identifies the actor');
SELECT is(pg_temp.leaves(), '{}'::TEXT[], 'token: a leaf its user lacks is not effective');
SELECT is(victual_auth.holds('STOCK_PURCHASE'), false, 'token: nor for holds()');
COMMIT;
BEGIN;
SELECT victual_auth.establish_token(9071, '{victual:read.all,victual:shopping}');
SELECT ok(victual_auth.holds('PRODUCTS_READ') AND victual_auth.holds('CONSUMPTION_EVENTS_READ'),
	'token: read.all includes both read scopes');
SELECT ok(NOT victual_auth.holds('SHOPPING_LIST_ITEMS_CREATE') AND NOT victual_auth.holds('STOCK_PURCHASE'),
	'token: neither the presented scopes nor the grant alone are sufficient');
SELECT throws_ok($$SELECT fixture_note_add('read-only')$$, '42501', 'victual: a read-only credential cannot write',
	'token: a write scope outside the grant cannot lift read-only');
SELECT throws_ok('SELECT victual_auth.establish_session(9011)', 'VC002', NULL, 'token: a session cannot replace it');
COMMIT;
BEGIN;
SELECT throws_ok($$SELECT victual_auth.establish_token(9071, '{ADMIN}')$$, 'VC004', NULL, 'token: a permission is not a scope');
SELECT throws_ok($$SELECT victual_auth.establish_token(9071, NULL)$$, 'VC004', NULL, 'token: a null scope array cannot remove the ceiling');
SELECT throws_ok($$SELECT victual_auth.establish_token(9071, '{victual:read.all}', 'unknown')$$, 'VC004', NULL, 'token: unknown profile');
SELECT throws_ok('SELECT victual_auth.current_principal()', 'VC001', NULL, 'token: a refusal leaves no context');
COMMIT;
BEGIN;
SELECT throws_ok($$SELECT victual_auth.add_package_version('p42', 1, '{SERVICE_ACCOUNTS_MANAGE}')$$,
	'23514', NULL, 'service: the version writer rejects management');
SELECT throws_ok($$SELECT victual_auth.add_package_version('p42', 1, '{STOCK_VIEW}')$$,
	'23514', NULL, 'service: a bundle must first be expanded');
SELECT throws_ok($$SELECT victual_auth.add_package_version('special-key/label-worker', 2, '{STOCK_PURCHASE}')$$,
	'23514', NULL, 'service: a typed package cannot acquire another operation');
SELECT throws_ok($$SELECT victual_auth.add_package_version('special-key/calendar-sharing', 2, '{STOCK_VIEW}')$$,
	'23514', NULL, 'service: a calendar package must still authorize the feed');
SELECT victual_auth.add_package_version('p42', 1, '{STOCK_PURCHASE}');
SELECT throws_ok($$SELECT victual_auth.add_package_version('p42', 1, '{PRODUCTS_READ}')$$,
	'23505', NULL, 'service: an existing version cannot be replaced');
INSERT INTO victual_auth.service_accounts (name) VALUES ('principal-client') RETURNING id AS account_id \gset
INSERT INTO victual_auth.service_credentials (service_account_id, issuer, client_id, subject, package, version)
	VALUES (:account_id, 'https://issuer.example', 'test-client', 'test-subject', 'p42', 1)
	RETURNING id AS credential_id \gset
SAVEPOINT service_collision;
INSERT INTO victual_auth.service_credentials (service_account_id, issuer, client_id, subject, package, version)
	VALUES (:account_id, 'https://issuer.invalid', 'other-service', 'principal-admin', 'p42', 1);
SELECT throws_ok($$SELECT victual_auth.establish_token(9071, '{victual:stock}')$$, 'VC004', NULL,
	'token: a service subject cannot act for the human user');
ROLLBACK TO service_collision;
INSERT INTO victual_auth.service_credentials (service_account_id, issuer, client_id, subject, package, version)
	VALUES (:account_id, 'https://issuer.invalid', 'principal-client', 'other-subject', 'p42', 1);
SELECT throws_ok($$SELECT victual_auth.establish_token(9071, '{victual:stock}')$$, 'VC004', NULL,
	'token: a service client cannot act on a delegated grant');
ROLLBACK TO service_collision;
RELEASE SAVEPOINT service_collision;
SELECT victual_auth.establish_service(:credential_id);
SELECT is(pg_temp.actor(), 'service ' || :credential_id || ' service=' || :account_id, 'service: it has no user');
SELECT is(pg_temp.leaves(), ARRAY['STOCK_PURCHASE'], 'service: it holds its package''s leaves and no administrator''s');
SELECT ok(victual_auth.holds('STOCK_PURCHASE') AND NOT victual_auth.holds('ADMIN') AND NOT victual_auth.holds('STOCK_VIEW'), 'service: holds() agrees');
SELECT lives_ok($$SELECT fixture_note_add('service')$$, 'service: it can write what its package allows');
SELECT throws_ok('SELECT victual_auth.establish_session(9011)', 'VC002', NULL, 'service: it cannot become a user');
COMMIT;
SELECT is((SELECT array_agg(DISTINCT service_account_id || coalesce(' ' || user_id, '')) FROM fixture_notes WHERE body = 'service'), ARRAY[:'account_id'], 'service: its write names the service account and no user');
BEGIN;
UPDATE victual_auth.service_credentials SET revoked_at = now() WHERE id = :credential_id;
SELECT throws_ok(format('SELECT victual_auth.establish_service(%s)', :credential_id),
	'VC004', NULL, 'service: a revoked credential cannot act');
ROLLBACK;
UPDATE victual_auth.service_accounts SET revoked_at = now() WHERE id = :account_id;
SELECT throws_ok(format('SELECT victual_auth.establish_service(%s)', :credential_id),
	'VC004', NULL, 'service: a revoked account cannot act');

-- A management leaf may reach a user through a group. The fast and full
-- SQL permission checks must agree before and after removal.
BEGIN;
INSERT INTO user_groups (name) VALUES ('service managers') RETURNING id AS group_id \gset
INSERT INTO group_roles (group_id, role_id) SELECT :group_id, id FROM roles WHERE code = 'ADMIN';
INSERT INTO group_members (group_id, user_id) VALUES (:group_id, 9002);
SELECT victual_auth.establish_session(9012);
SELECT ok(victual_auth.holds('SERVICE_ACCOUNTS_MANAGE') AND 'SERVICE_ACCOUNTS_MANAGE' = ANY(pg_temp.leaves()),
	'group: both grant checks grant service management');
DELETE FROM group_members WHERE group_id = :group_id;
SELECT ok(NOT victual_auth.holds('SERVICE_ACCOUNTS_MANAGE') AND NOT 'SERVICE_ACCOUNTS_MANAGE' = ANY(pg_temp.leaves()),
	'group: both revoke it when membership ends');
ROLLBACK;

-- Special-purpose keys ------------------------------------------------------------------------------

BEGIN;
SELECT victual_auth.establish_service(pg_temp.credential(9031));
SELECT is(pg_temp.actor(), (SELECT 'service ' || id || ' service=' || service_account_id FROM victual_auth.service_credentials WHERE api_key_id = 9031),
	'calendar key: only the service acts');
SELECT is(to_regprocedure('victual_auth.establish_special_key(integer)'), NULL::regprocedure, 'the version zero entry point is retired');
SELECT throws_ok('SELECT victual_auth.establish_service(-1)', 'VC004', NULL, 'a missing service credential is refused');
SELECT is(pg_temp.leaves(), ARRAY['BATTERIES_VIEW', 'CALENDAR_VIEW', 'CHORES_VIEW', 'MEALPLAN_VIEW', 'STOCK_VIEW', 'TASKS_VIEW'], 'calendar key: it reads what a feed shows');
SELECT is_empty($$SELECT name FROM permission_hierarchy WHERE victual_auth.holds(name) IS DISTINCT FROM (name = ANY ((SELECT pg_temp.leaves())::TEXT[]))$$,
	'calendar key: and nothing else its owner, an administrator, holds');
SELECT throws_ok($$SELECT fixture_note_add('calendar')$$, '42501', NULL, 'calendar key: it writes nothing');
SELECT throws_ok('SELECT victual_auth.establish_session(9011)', 'VC002', NULL, 'calendar key: it cannot become its owner');
COMMIT;
BEGIN;
SELECT victual_auth.establish_service(pg_temp.credential(9032));
SELECT is(pg_temp.leaves(), ARRAY['LABEL_ARTIFACT_BYTES_READ', 'LABEL_ATTEMPTS_CLAIM', 'LABEL_ATTEMPTS_HEARTBEAT', 'LABEL_ATTEMPTS_REPORT',
	'LABEL_ATTEMPT_EVIDENCE_REPORT', 'LABEL_PRINTER_STATUS_REPORT', 'LABEL_WORKER_REGISTER'], 'worker key: its package');
SELECT is_empty('SELECT name FROM permission_hierarchy WHERE victual_auth.holds(name)', 'worker key: nothing a user could hold');
COMMIT;
BEGIN;
SELECT victual_auth.establish_service(pg_temp.credential(9033));
SELECT is(pg_temp.leaves(), ARRAY['LABEL_ATTEMPT_EVIDENCE_REPORT'], 'verifier key: its package');
COMMIT;
BEGIN;
SELECT victual_auth.establish_service(pg_temp.credential(9034));
SELECT is(pg_temp.leaves(), ARRAY['LABEL_ASSET_BYTES_READ', 'LABEL_RENDER_FAILURES_REPORT', 'LABEL_RENDER_REQUESTS_CLAIM', 'LABEL_RENDER_RESULTS_ATTACH'], 'renderer key: its package');
SELECT is_empty('SELECT name FROM permission_hierarchy WHERE victual_auth.holds(name)', 'renderer key: nothing a user could hold');
COMMIT;

-- One statement after BEGIN, shared with ADR-0062's settings ------------------------------------------

BEGIN;
SELECT set_config('victual.request_id', 'r1', true), set_config('application_name', 'victual/r1', true), victual_auth.establish_session(9011) \g /dev/null
SELECT is(current_setting('victual.request_id') || ' ' || pg_temp.actor(), 'r1 user_session 9011 user=9001', 'prologue: one statement sets both');
COMMIT;
BEGIN;
\set ON_ERROR_STOP off
SELECT set_config('victual.request_id', 'r2', true), victual_auth.establish_session(9014) \g /dev/null
\set prologue :LAST_ERROR_SQLSTATE
SELECT 1 \g /dev/null
\set afterwards :LAST_ERROR_SQLSTATE
\set ON_ERROR_STOP on
ROLLBACK;
SELECT is(:'prologue' || ' ' || :'afterwards', 'VC004 25P02', 'prologue: a refused credential leaves a transaction that can do nothing');

SELECT * FROM finish();
