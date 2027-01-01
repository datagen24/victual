-- Synthetic household on the released 0.5.5 schema. No candidate functions here.
INSERT INTO roles (code, name) VALUES ('EDITOR', 'Editor'), ('EMPTY', 'Unassigned');
INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r, permission_hierarchy p
WHERE r.code = 'EDITOR' AND p.name = 'MASTER_DATA_EDIT';

INSERT INTO users (username, password)
SELECT 'fixture-' || code, 'unused' FROM roles;
INSERT INTO user_roles (user_id, role_id)
SELECT u.id, r.id FROM users u JOIN roles r ON u.username = 'fixture-' || r.code;
INSERT INTO users (username, password) VALUES ('direct', 'unused'), ('former', 'unused');
INSERT INTO user_permissions (user_id, permission_id)
SELECT u.id, p.id FROM users u, permission_hierarchy p
WHERE u.username = 'direct' AND p.name IN ('TASKS', 'STOCK_VIEW', 'MASTER_DATA_ADD');

-- Keep the calendar sharing secret as issued. Every other type stores a digest.
INSERT INTO api_keys (user_id, description, key_type, read_only, expires, api_key)
SELECT u.id, k.label, k.kind, k.ro, now() + interval '1 day',
	CASE WHEN k.kind = 'special-purpose-calendar-ical' THEN 'test-' || k.label
		ELSE encode(sha256(convert_to('test-' || k.label, 'UTF8')), 'hex') END
FROM (VALUES
	('direct', 'full', 'default', 0),
	('direct', 'limited', 'default', 1),
	('direct', 'assistant', 'mcp', 0),
	('fixture-EMPTY', 'empty', 'default', 0),
	('fixture-ADULT', 'adult', 'default', 0),
	('fixture-ADULT', 'calendar', 'special-purpose-calendar-ical', 0),
	('fixture-EDITOR', 'editor', 'default', 0),
	('admin', 'worker', 'label-worker', 0),
	('admin', 'verifier', 'label-verifier', 0),
	('admin', 'renderer', 'label-renderer', 0),
	('former', 'old-key', 'default', 0),
	('former', 'old-feed', 'special-purpose-calendar-ical', 0),
	('former', 'old-worker', 'label-worker', 0)
) k(owner_name, label, kind, ro) JOIN users u ON u.username = k.owner_name;
DELETE FROM users WHERE username = 'former';
INSERT INTO tasks (name) VALUES ('Adult deletion'), ('Editor deletion');
