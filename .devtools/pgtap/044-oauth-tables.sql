-- migrations/0325.pgsql.sql (plan 47 piece 1): user_identities, oauth_clients, oauth_grants and
-- oauth_signing_keys. migrations/0328.pgsql.sql (piece 3): oauth_link_requests.
-- migrations/0329.pgsql.sql (piece 5): oauth_grants.used_scopes.
-- migrations/0331.pgsql.sql (piece 8): oauth_sessions and oauth_login_settings.
--
-- The tables' own rules: one user per (issuer, subject), one live client per slot, no registration
-- token on a freed client, one grant per client and user, and what deleting a user or a client does.
-- Exposure, the slot race and the importer are covered by tests/Pgsql/OAuthTablesTest.php.
--
-- The whole file runs in one transaction and rolls back.

BEGIN;

SELECT plan(49);

SELECT has_table('user_identities');
SELECT has_table('oauth_clients');
SELECT has_table('oauth_grants');
SELECT has_table('oauth_signing_keys');
SELECT has_table('oauth_link_requests');
SELECT has_table('oauth_sessions');
SELECT has_table('oauth_login_settings');

INSERT INTO users (id, username, password) VALUES (94400, 'k44 owner', 'fixture'), (94401, 'k44 other', 'fixture'), (94402, 'k44 admin', 'fixture');

-- Identity links
SELECT lives_ok($$INSERT INTO user_identities (issuer, subject, user_id, created_by_user_id) VALUES ('https://k44/a', 'sub-1', 94400, 94402)$$, 'a subject is linked to a user');
SELECT throws_ok($$INSERT INTO user_identities (issuer, subject, user_id) VALUES ('https://k44/a', 'sub-1', 94401)$$, '23505', NULL, 'a linked subject cannot be linked to another user');
SELECT lives_ok($$INSERT INTO user_identities (issuer, subject, user_id) VALUES ('https://k44/b', 'sub-1', 94401)$$, 'the same subject at another issuer is another identity');
SELECT lives_ok($$INSERT INTO user_identities (issuer, subject, user_id) VALUES ('https://k44/a', 'sub-2', 94400)$$, 'a user may have several links to one issuer');
SELECT throws_ok($$INSERT INTO user_identities (issuer, subject, user_id) VALUES ('https://k44/a', '', 94400)$$, '23514', NULL, 'an empty subject is refused');
SELECT throws_ok($$INSERT INTO user_identities (issuer, subject, user_id) VALUES ('https://k44/a', repeat('s', 256), 94400)$$, '23514', NULL, 'a subject over 255 characters is refused');
SELECT throws_ok($$INSERT INTO user_identities (issuer, subject, user_id) VALUES ('https://k44/a', 'sub-3', 94499)$$, '23503', NULL, 'a link needs a user that exists');

-- Clients and slots
SELECT lives_ok($$INSERT INTO oauth_clients (id, client_id, slot, redirect_uris, scopes) VALUES (94400, 'k44-1', 'slot-01', '{http://127.0.0.1/cb}', '{victual:read.base}')$$, 'a client is stored before it has a registration token');
SELECT throws_ok($$INSERT INTO oauth_clients (client_id, slot, redirect_uris, scopes) VALUES ('k44-2', 'slot-01', '{http://127.0.0.1/cb}', '{victual:read.base}')$$, '23505', NULL, 'a slot holds one live client');
SELECT throws_ok($$INSERT INTO oauth_clients (client_id, slot, redirect_uris, scopes) VALUES ('k44-1', 'slot-02', '{http://127.0.0.1/cb}', '{victual:read.base}')$$, '23505', NULL, 'a client id is used once');
SELECT throws_ok($$INSERT INTO oauth_clients (client_id, slot, redirect_uris, scopes) VALUES ('k44-3', 'one', '{http://127.0.0.1/cb}', '{victual:read.base}')$$, '23514', NULL, 'a slot has the name the realm recipe gives it');
SELECT throws_ok($$INSERT INTO oauth_clients (client_id, slot, redirect_uris, scopes) VALUES ('k44-3', 'slot-03', '{}', '{victual:read.base}')$$, '23514', NULL, 'a client needs a redirect URI');
SELECT throws_ok($$INSERT INTO oauth_clients (client_id, slot, redirect_uris, scopes) VALUES ('k44-3', 'slot-03', '{http://127.0.0.1/cb}', ARRAY['victual:read.base', NULL])$$, '23514', NULL, 'a scope list holds no NULL');
UPDATE oauth_clients SET registration_token = 'ciphertext' WHERE id = 94400;
SELECT throws_ok($$UPDATE oauth_clients SET freed_at = now() WHERE id = 94400$$, '23514', NULL, 'a freed client keeps no registration token');
SELECT lives_ok($$UPDATE oauth_clients SET freed_at = now(), registration_token = NULL WHERE id = 94400$$, 'a client is freed with its token removed');
SELECT lives_ok($$INSERT INTO oauth_clients (id, client_id, slot, redirect_uris, scopes) VALUES (94401, 'k44-4', 'slot-01', '{http://127.0.0.1/cb}', '{victual:read.base}')$$, 'a freed row does not stop a new client taking its slot');

-- Grants
SELECT lives_ok($$INSERT INTO oauth_grants (oauth_client_id, user_id, scope_ceiling) VALUES (94401, 94400, '{victual:read.base}'), (94401, 94401, '{}')$$, 'two users can each hold a grant for one client');
SELECT throws_ok($$INSERT INTO oauth_grants (oauth_client_id, user_id, scope_ceiling) VALUES (94401, 94400, '{victual:stock}')$$, '23505', NULL, 'a client and user have one grant');
SELECT is((SELECT count(*) FROM oauth_grants WHERE oauth_client_id = 94401 AND used_scopes = '{}'), 2::BIGINT, 'a new grant has used no scope');
SELECT throws_ok($$UPDATE oauth_grants SET used_scopes = ARRAY['victual:read.base', NULL]$$, '23514', NULL, 'a list of used scopes holds no NULL');
SELECT throws_ok($$DELETE FROM oauth_clients WHERE id = 94401$$, '23503', NULL, 'a client with a grant cannot be deleted');

-- Signing keys
SELECT lives_ok($$INSERT INTO oauth_signing_keys (issuer, attempted_at) VALUES ('https://k44/a', now())$$, 'a failed first fetch is recorded without keys');
SELECT throws_ok($$UPDATE oauth_signing_keys SET key_set = '{"keys": []}' WHERE issuer = 'https://k44/a'$$, '23514', NULL, 'a key set has the time it was fetched');
SELECT lives_ok($$UPDATE oauth_signing_keys SET key_set = '{"keys": []}', fetched_at = now() WHERE issuer = 'https://k44/a'$$, 'a key set is stored');
SELECT throws_ok($$UPDATE oauth_signing_keys SET key_set = '[]' WHERE issuer = 'https://k44/a'$$, '23514', NULL, 'a key set is a JSON object');

-- Link attempts
INSERT INTO sessions (id, session_key, user_id) VALUES (94400, 'k44 session', 94400);
SELECT lives_ok($$INSERT INTO oauth_link_requests VALUES (94400, repeat('a', 64), 'nonce', repeat('v', 43), now())$$, 'a session starts a link');
SELECT throws_ok($$INSERT INTO oauth_link_requests VALUES (94400, repeat('b', 64), 'nonce', repeat('v', 43), now())$$, '23505', NULL, 'a session has one attempt');
SELECT throws_ok($$UPDATE oauth_link_requests SET state_hash = 'state'$$, '23514', NULL, 'state is stored as a hash');
SELECT throws_ok($$UPDATE oauth_link_requests SET code_verifier = 'short'$$, '23514', NULL, 'a verifier has the length RFC 7636 asks for');

-- Sessions that a sign-in opened
SELECT lives_ok($$INSERT INTO oauth_sessions VALUES (94400, 'https://k44/a', 'sub-1', 'token')$$, 'a sign-in opens a session');
SELECT throws_ok($$INSERT INTO oauth_sessions VALUES (94400, 'https://k44/a', 'sub-2', 'token')$$, '23505', NULL, 'one sign-in per session');
SELECT throws_ok($$UPDATE oauth_sessions SET id_token = ''$$, '23514', NULL, 'the ID token is there');
DELETE FROM sessions WHERE id = 94400;
SELECT is((SELECT count(*) FROM oauth_link_requests), 0::BIGINT, 'an ended session takes its attempt with it');
SELECT is((SELECT count(*) FROM oauth_sessions), 0::BIGINT, 'and what is known of its sign-in');

-- Whether Keycloak is required
SELECT lives_ok($$INSERT INTO oauth_login_settings (required, changed_by_user_id) VALUES (true, 94402)$$, 'the setting is stored');
SELECT throws_ok($$INSERT INTO oauth_login_settings (required) VALUES (false)$$, '23505', NULL, 'once');
SELECT throws_ok($$INSERT INTO oauth_login_settings (id, required) VALUES (false, false)$$, '23514', NULL, 'in one row');

-- Deleting users
DELETE FROM users WHERE id = 94402;
SELECT is((SELECT count(*) FROM user_identities WHERE subject = 'sub-1' AND issuer = 'https://k44/a' AND created_by_user_id IS NULL), 1::BIGINT, 'a link survives the user who created it');
SELECT is((SELECT required FROM oauth_login_settings WHERE changed_by_user_id IS NULL), true, 'and so does the setting');
DELETE FROM users WHERE id = 94400;
SELECT is((SELECT count(*) FROM user_identities WHERE user_id = 94400), 0::BIGINT, 'a deleted user takes their links with them');
SELECT is((SELECT count(*) FROM oauth_grants WHERE user_id = 94400), 0::BIGINT, 'and their grants');
SELECT is((SELECT count(*) FROM oauth_grants WHERE user_id = 94401), 1::BIGINT, 'but not another user''s grant for the same client');

SELECT * FROM finish();
ROLLBACK;
