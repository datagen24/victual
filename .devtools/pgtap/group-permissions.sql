-- Plan 42 piece 11, migration 0333. Rehearse the upgrade and then assign
-- overlapping roles through direct, manual and provider-managed paths.
BEGIN;
SELECT plan(23);

SELECT set_eq(
	$$SELECT c.name || '/' || p.name FROM permission_hierarchy c JOIN permission_hierarchy p ON c.parent = p.id
	  WHERE c.name LIKE 'GROUPS\_%' OR c.name = 'GROUP_MEMBERS_UPDATE'$$,
	ARRAY['GROUPS_READ/USERS_READ', 'GROUPS_CREATE/USERS_EDIT', 'GROUPS_UPDATE/USERS_EDIT',
		'GROUPS_DELETE/USERS_EDIT', 'GROUP_MEMBERS_UPDATE/USERS_EDIT'],
	'fresh install attaches the five leaves to the existing user gates');
DELETE FROM permission_hierarchy WHERE name LIKE 'GROUPS\_%' OR name = 'GROUP_MEMBERS_UPDATE';
INSERT INTO users (id, username, password) VALUES (9731, 'group-reader', 'x'), (9732, 'group-editor', 'x');
INSERT INTO user_roles (user_id, role_id) SELECT 9731, id FROM roles WHERE code = 'ADULT';
INSERT INTO user_permissions (user_id, permission_id) SELECT 9732, id FROM permission_hierarchy WHERE name = 'USERS_EDIT';
INSERT INTO api_keys (id, api_key, user_id) VALUES (9732, 'group-test-key', 9732);
CREATE TEMP TABLE before_groups AS SELECT permission_snapshot_record() AS snapshot;
SELECT lives_ok($$SELECT permission_group_seed()$$, 'the seed runs on upgrade');
SELECT is(permission_upgrade_assert((SELECT snapshot FROM before_groups), '{}', '[]', 'groups'), 0,
	'the upgrade changes no access for any user, key or role');
SELECT set_eq($$SELECT permission_name FROM user_permissions_resolved WHERE user_id = 9731 AND permission_name LIKE 'GROUP%'$$,
	ARRAY['GROUPS_READ'], 'the Adult role gives group read alone');
SELECT is((SELECT count(*) FROM permission_principal_sets() WHERE principal_kind = 'api_key' AND principal_id = 9732
	AND permission_name LIKE 'GROUP%'), 5::BIGINT, 'a key follows its owner through the upgrade');
SELECT lives_ok($$SELECT permission_group_seed()$$, 'reapplying the seed succeeds');
UPDATE permission_hierarchy SET parent = (SELECT id FROM permission_hierarchy WHERE name = 'USERS_READ')
WHERE name = 'GROUPS_DELETE';
SELECT throws_ok($$SELECT permission_group_seed()$$, 'VP057', 'GROUPS_DELETE must be under USERS_EDIT',
	'a misplaced leaf aborts the upgrade');
UPDATE permission_hierarchy SET parent = (SELECT id FROM permission_hierarchy WHERE name = 'USERS_EDIT')
WHERE name = 'GROUPS_DELETE';

INSERT INTO user_groups (id, name, provider_mapping) VALUES (9731, 'House', NULL), (9732, 'Team', 'issuer/team');
SELECT throws_ok($$INSERT INTO user_groups (name) VALUES ('House')$$, '23505', NULL, 'group names are unique');
SELECT throws_ok($$INSERT INTO user_groups (name) VALUES (' ')$$, '23514', NULL, 'blank names are refused');
SELECT throws_ok($$INSERT INTO user_groups (name, provider_mapping) VALUES ('Other', '')$$,
	'23514', NULL, 'a provider-managed group names its mapping');

INSERT INTO group_members (group_id, user_id) VALUES (9731, 9732), (9732, 9732);
INSERT INTO group_roles (group_id, role_id) SELECT g.id, r.id FROM user_groups g CROSS JOIN roles r
WHERE g.id IN (9731, 9732) AND r.code = 'GUEST';
SELECT throws_ok($$INSERT INTO group_members VALUES (9731, 9732)$$, '23505', NULL, 'membership is unique');
SELECT throws_ok($$INSERT INTO group_roles SELECT 9731, id FROM roles WHERE code = 'GUEST'$$, '23505', NULL,
	'role assignment is unique within the group');
SELECT is_empty($$SELECT FROM user_roles WHERE user_id = 9732$$, 'the member has no direct role');
SELECT is((SELECT via_roles FROM uihelper_user_permissions WHERE user_id = 9732 AND permission_name = 'PRODUCTS_READ'),
	'GUEST', 'a role inherited twice appears only once');
SELECT is((SELECT count(*) FROM permission_principal_sets() WHERE principal_kind = 'api_key' AND principal_id = 9732
	AND permission_name = 'PRODUCTS_READ'), 1::BIGINT, 'the key inherits the same leaf once');
INSERT INTO user_roles (user_id, role_id) SELECT 9732, id FROM roles WHERE code IN ('CHILD', 'GUEST');
INSERT INTO user_permissions (user_id, permission_id) SELECT 9732, id FROM permission_hierarchy WHERE name = 'PRODUCTS_READ';
SELECT is((SELECT count(*) FROM user_permissions_resolved WHERE user_id = 9732 AND permission_name = 'PRODUCTS_READ'),
	1::BIGINT, 'overlapping direct, role and group grants give one effective leaf');
SELECT is((SELECT via_roles FROM uihelper_user_permissions WHERE user_id = 9732 AND permission_name = 'PRODUCTS_READ'),
	'CHILD,GUEST', 'the editor shows distinct role codes in order');
DELETE FROM user_roles WHERE user_id = 9732;
DELETE FROM group_members WHERE group_id = 9731;
DELETE FROM user_permissions WHERE user_id = 9732;
SELECT is((SELECT has_permission FROM uihelper_user_permissions WHERE user_id = 9732 AND permission_name = 'PRODUCTS_READ'),
	1, 'the remaining membership still supplies the leaf');
DELETE FROM user_groups WHERE id = 9732;
SELECT is_empty($$SELECT FROM group_members WHERE group_id = 9732$$, 'deleting a group removes its members');
SELECT is_empty($$SELECT FROM group_roles WHERE group_id = 9732$$, 'deleting a group removes its roles');
SELECT is_empty($$SELECT FROM user_permissions_resolved WHERE user_id = 9732$$, 'removing the final path revokes access');
INSERT INTO group_members VALUES (9731, 9732);
DELETE FROM api_keys WHERE id = 9732;
DELETE FROM users WHERE id = 9732;
SELECT is_empty($$SELECT FROM group_members WHERE user_id = 9732$$, 'deleting a user removes membership');
DELETE FROM roles WHERE code = 'GUEST';
SELECT is_empty($$SELECT FROM group_roles WHERE group_id = 9731$$, 'deleting a role removes its assignment');

SELECT * FROM finish();
ROLLBACK;
