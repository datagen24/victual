-- Before the cut-over at 0322: baseline, 0266, 0301.
-- @depends: permission_tree
CREATE OR REPLACE VIEW user_permissions_resolved AS
SELECT u.id AS id, u.id AS user_id, pt.name AS permission_name
FROM permission_tree pt CROSS JOIN users u
WHERE pt.id IN (
 SELECT permission_id FROM user_permissions WHERE user_id = u.id
 UNION
 SELECT rp.permission_id FROM user_roles ur JOIN role_permissions rp ON rp.role_id = ur.role_id
 WHERE ur.user_id = u.id
);
GRANT SELECT ON user_permissions_resolved TO {{role:auth_owner}};
