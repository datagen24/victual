-- ADR-0057 decision 4. Exercise migration 0335 independently of the forms.
BEGIN;
SELECT plan(8);

INSERT INTO users (id, username, password) VALUES (9721, 'agent-administrator', 'x');
INSERT INTO user_permissions (user_id, permission_id)
SELECT 9721, id FROM permission_hierarchy WHERE name = 'ADMIN';
SELECT is((SELECT kind FROM users WHERE id = 9721), 'human', 'existing inserts still create human users');
SELECT throws_ok($$UPDATE users SET administrator_id = 9721 WHERE id = 9721$$,
	'23514', NULL, 'a human account does not take an agent administrator');
SELECT throws_ok($$INSERT INTO users (username, password, kind, password_unusable) VALUES ('no-owner', '', 'agent', 1)$$,
	'23514', NULL, 'an agent needs an administrator');
INSERT INTO users (id, username, password, kind, password_unusable, administrator_id)
VALUES (9722, 'agent-account', '', 'agent', 1, 9721);
SELECT is_empty('SELECT FROM user_permissions_resolved WHERE user_id = 9722', 'the agent inherits no administrator grants');
SELECT throws_ok($$UPDATE users SET password = 'x' WHERE id = 9722$$,
	'23514', NULL, 'an agent cannot store a password hash');
SELECT throws_ok($$UPDATE users SET password_unusable = 0 WHERE id = 9722$$,
	'23514', NULL, 'password login cannot be enabled');
SELECT throws_ok($$UPDATE users SET administrator_id = 9722 WHERE id = 9722$$,
	'23514', NULL, 'an agent cannot administer itself');
SELECT throws_ok($$DELETE FROM users WHERE id = 9721$$,
	'23503', NULL, 'deleting the administrator cannot orphan the agent');
SELECT * FROM finish();
ROLLBACK;
