-- Before the cut-over at 0322: baseline, 0266, 0301.
-- @depends: permission_tree, user_roles_resolved
CREATE OR REPLACE VIEW user_permissions_resolved AS
SELECT DISTINCT u.id AS id, u.id AS user_id, pt.name AS permission_name
FROM users u
JOIN (
	SELECT user_id, permission_id FROM user_permissions
	UNION ALL
	SELECT ur.user_id, rp.permission_id
	FROM user_roles_resolved ur JOIN role_permissions rp ON rp.role_id = ur.role_id
) grants ON grants.user_id = u.id
JOIN permission_tree pt ON pt.id = grants.permission_id;
GRANT SELECT ON user_permissions_resolved TO {{role:auth_owner}};
