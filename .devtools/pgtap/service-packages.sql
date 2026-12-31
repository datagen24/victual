-- Plan 42 piece 12, ADR-0057 decision 7 and ADR-0063 decision 2.
-- The previous entry point read version zero. Backfill and new issuance
-- must agree on the same leaves without giving a service its creator's grants.
BEGIN;
SELECT plan(23);

SELECT is((SELECT count(*) FROM victual_auth.service_accounts WHERE builtin_package IS NOT NULL),
	4::BIGINT, 'one account per classic service');
SELECT set_eq(
	$$SELECT package, leaves FROM victual_auth.package_versions WHERE version = 1$$,
	$$SELECT package, leaves FROM victual_auth.package_versions WHERE version = 0$$,
	'all four classic packages preserve the exact rights in version zero');

DELETE FROM permission_hierarchy WHERE name = 'SERVICE_ACCOUNTS_MANAGE';
CREATE TEMP TABLE before_services AS SELECT permission_snapshot_record() AS snapshot;
SELECT lives_ok('SELECT permission_service_seed()', 'the management seed runs');
SELECT is(permission_upgrade_assert((SELECT snapshot FROM before_services), '{}', '[]', 'services'), 0,
	'only holders of the old parent receive the new leaf');
UPDATE permission_hierarchy SET parent = (SELECT id FROM permission_hierarchy WHERE name = 'USERS_EDIT')
	WHERE name = 'SERVICE_ACCOUNTS_MANAGE';
SELECT throws_ok('SELECT permission_service_seed()', 'VP057', NULL, 'a different parent stops the upgrade');

-- Simulate old keys on a database before the trigger was installed.
ALTER TABLE api_keys DISABLE TRIGGER pin_service_key;
INSERT INTO api_keys (api_key, user_id, key_type, expires)
SELECT 'pre-service-' || key_type, 1, key_type, now() + interval '1 day' FROM victual_auth.api_key_types;
ALTER TABLE api_keys ENABLE TRIGGER pin_service_key;
DELETE FROM victual_auth.service_credentials;
DELETE FROM victual_auth.service_accounts;
CREATE TEMP TABLE before_pins AS SELECT permission_snapshot_record() AS snapshot;
UPDATE victual_auth.package_versions SET leaves = '{LABEL_ATTEMPTS_CLAIM}'
	WHERE package = 'special-key/label-worker' AND version = 1;
SELECT throws_ok('SELECT service_account_seed()', 'VP057', NULL, 'a changed v1 stops the backfill');
SELECT is_empty($$SELECT FROM victual_auth.service_credentials c JOIN api_keys k ON k.id = c.api_key_id
	WHERE k.api_key LIKE 'pre-service-%'$$, 'no key moved on failure');
UPDATE victual_auth.package_versions v1 SET leaves = v0.leaves FROM victual_auth.package_versions v0
	WHERE v0.package = v1.package AND v0.version = 0 AND v1.version = 1;
SELECT lives_ok('SELECT service_account_seed()', 'the corrected backfill succeeds');
SELECT is(permission_upgrade_assert((SELECT snapshot FROM before_pins), '{}', '[]', 'backfill'), 0,
	'the upgrade preserves every old package, including the keys of administrators');
INSERT INTO permission_hierarchy (name, parent) SELECT 'FUTURE_READ', id FROM permission_hierarchy WHERE name = 'STOCK_VIEW';
SELECT is(permission_upgrade_assert((SELECT snapshot FROM before_pins), '{}', '[]', 'future'), 0,
	'a future leaf below STOCK_VIEW does not enter a service package');
SELECT set_eq(
	$$SELECT k.key_type, a.builtin_package, c.package, c.version, p.leaves FROM api_keys k
	JOIN victual_auth.service_credentials c ON c.api_key_id = k.id
	JOIN victual_auth.service_accounts a ON a.id = c.service_account_id
	JOIN victual_auth.package_versions p ON p.package = c.package AND p.version = c.version
	WHERE k.api_key LIKE 'pre-service-%'$$,
	$$SELECT t.key_type, t.package AS builtin_package, t.package, 1 AS version, p.leaves FROM victual_auth.api_key_types t
	JOIN victual_auth.package_versions p ON p.package = t.package AND p.version = 0 WHERE t.class = 'special'$$,
	'only machine keys move, and each gets exactly the old package');

SELECT throws_ok($$UPDATE api_keys SET key_type = 'default' WHERE api_key = 'pre-service-label-worker'$$,
	'23514', NULL, 'a machine key cannot turn into a user credential');
SELECT throws_ok($$UPDATE api_keys SET user_id = 2 WHERE api_key = 'pre-service-special-purpose-calendar-ical'$$,
	'23514', NULL, 'the calendar subject is fixed');
INSERT INTO victual_auth.package_versions VALUES ('special-key/label-worker', 2, '{LABEL_ATTEMPTS_CLAIM}');
UPDATE victual_auth.service_credentials SET version = 2 WHERE api_key_id =
	(SELECT id FROM api_keys WHERE api_key = 'pre-service-label-worker');
SELECT lives_ok('SELECT service_account_seed()', 'backfill can be replayed');
INSERT INTO api_keys (api_key, user_id, key_type, rotated_from_id)
SELECT 'successor-key', user_id, key_type, id FROM api_keys WHERE api_key = 'pre-service-label-worker';
SELECT is((SELECT version FROM victual_auth.service_credentials c JOIN api_keys k ON k.id = c.api_key_id
	WHERE k.api_key = 'successor-key'), 2, 'rotation preserves the explicit narrower version');
UPDATE victual_auth.service_credentials SET revoked_at = now() WHERE api_key_id =
	(SELECT id FROM api_keys WHERE api_key = 'successor-key');
SELECT throws_ok($$INSERT INTO api_keys (api_key, user_id, key_type, rotated_from_id)
	SELECT 'invalid-successor-key', user_id, key_type, id FROM api_keys WHERE api_key = 'successor-key'$$,
	'VC004', NULL, 'rotation refuses revoked credentials');
SELECT throws_ok($$INSERT INTO api_keys (api_key, user_id, key_type, rotated_from_id)
	SELECT 'invalid-successor-key', user_id, 'label-renderer', id FROM api_keys WHERE api_key = 'pre-service-label-worker'$$,
	'VC004', NULL, 'rotation cannot cross a key type');
SELECT throws_ok($$INSERT INTO api_keys (api_key, user_id, key_type, rotated_from_id)
	SELECT 'invalid-owner', user_id + 1, key_type, id FROM api_keys WHERE api_key = 'pre-service-label-worker'$$,
	'VC004', NULL, 'rotation cannot transfer ownership');
SELECT throws_ok($$INSERT INTO victual_auth.service_credentials
	(service_account_id, issuer, client_id, subject, package, version, maximum_package)
	SELECT id, 'https://issuer.example', 'no-worker', 'client-subject', 'special-key/label-worker', 1, 'special-key/label-worker'
	FROM victual_auth.service_accounts LIMIT 1$$,
	'23514', NULL, 'a label client must have a worker');
SELECT throws_ok($$INSERT INTO victual_auth.retired_package_versions VALUES ('special-key/label-worker', 1)$$,
	'23514', NULL, 'the default static issuance target cannot retire');

INSERT INTO users (id, username, password) VALUES (9751, 'calendar-subject', 'fixture');
INSERT INTO api_keys (api_key, user_id, key_type) VALUES
	('this-feed', 9751, 'special-purpose-calendar-ical'), ('this-worker', 9751, 'label-worker');
DELETE FROM users WHERE id = 9751;
SELECT is_empty($$SELECT FROM api_keys WHERE api_key = 'this-feed'$$, 'deleting a calendar subject removes the subscription');
SELECT is((SELECT count(*) FROM api_keys WHERE api_key = 'this-worker'), 1::BIGINT, 'a label credential survives its provisioner');
SELECT throws_ok($$INSERT INTO api_keys (api_key, user_id, key_type) VALUES ('new-feed', 9751, 'special-purpose-calendar-ical')$$,
	'VC004', NULL, 'a new subscription requires an existing subject');

SELECT * FROM finish();
ROLLBACK;
