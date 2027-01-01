-- ADR-0044 and ADR-0057. The upgrade comparison must use the same ceiling as requests.
BEGIN;
SELECT plan(11);

INSERT INTO users (id, username, password) VALUES (9731, 'scope-owner', 'fixture');
INSERT INTO user_permissions (user_id, permission_id)
SELECT 9731, id FROM permission_hierarchy WHERE name = 'STOCK_VIEW';
INSERT INTO api_keys (id, api_key, user_id) VALUES (9731, 'legacy', 9731);
INSERT INTO api_keys (id, api_key, user_id, scoped) VALUES (9732, 'narrow', 9731, 1);

SELECT is((SELECT scoped::INTEGER FROM api_keys WHERE id = 9731), 0, 'legacy inserts keep the owner''s permissions');
SELECT throws_ok('UPDATE api_keys SET scoped = 2 WHERE id = 9731', '23514', NULL, 'the flag accepts only zero or one');
SELECT throws_ok($$INSERT INTO api_keys (api_key, user_id, key_type, scoped) VALUES ('special', 9731, 'label-worker', 1)$$,
	'23514', NULL, 'a service key cannot carry a user permission scope');
SELECT throws_ok('INSERT INTO api_key_permissions VALUES (9732, -1)', '23503', NULL, 'a grant must name an existing permission');
SELECT throws_ok('INSERT INTO api_key_permissions SELECT -1, id FROM permission_hierarchy WHERE name = ''ADMIN''',
	'23503', NULL, 'a grant must name an existing key');

INSERT INTO api_key_permissions (api_key_id, permission_id)
SELECT 9732, id FROM permission_hierarchy WHERE name IN ('PRODUCTS_READ', 'STOCK_PURCHASE', 'STOCK_PRICES_VIEW');
SELECT throws_ok('INSERT INTO api_key_permissions SELECT 9732, id FROM permission_hierarchy WHERE name = ''PRODUCTS_READ''',
	'23505', NULL, 'direct grants are unique');
SELECT is((SELECT count(*)::INTEGER FROM api_key_permissions_resolved WHERE api_key_id = 9732 AND permission_name = 'STOCK_PRICES_VIEW'),
	1, 'a direct grant and its parent confer the permission once');
SELECT set_eq($$SELECT permission_name FROM permission_principal_sets() WHERE principal_kind = 'api_key' AND principal_id = 9731$$,
	$$SELECT permission_name FROM user_permissions_resolved WHERE user_id = 9731$$, 'an unscoped key carries the full owner set');
SELECT results_eq($$SELECT permission_name FROM permission_principal_sets() WHERE principal_kind = 'api_key' AND principal_id = 9732$$,
	$$VALUES ('PRODUCTS_READ'::TEXT)$$, 'the comparison reports only permissions that both key and owner hold');
DELETE FROM user_permissions WHERE user_id = 9731;
SELECT results_eq($$SELECT permission_name FROM permission_principal_sets() WHERE principal_kind = 'api_key' AND principal_id = 9732$$,
	$$VALUES (NULL::TEXT)$$, 'after owner demotion the key still appears, with no permissions');
DELETE FROM api_keys WHERE id = 9732;
SELECT is_empty('SELECT FROM api_key_permissions WHERE api_key_id = 9732', 'revocation removes all selections');

SELECT * FROM finish();
ROLLBACK;
