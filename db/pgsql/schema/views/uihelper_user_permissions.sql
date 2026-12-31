-- Before the cut-over at 0322: baseline, 0266, 0301.
-- @depends: permission_tree, user_permissions_resolved, user_roles_resolved
CREATE OR REPLACE VIEW uihelper_user_permissions AS
SELECT ph.id AS id, u.id AS user_id, ph.name AS permission_name, ph.id AS permission_id,
 CASE WHEN EXISTS (SELECT 1 FROM user_permissions_resolved pc
                   WHERE pc.user_id = u.id AND pc.permission_name = ph.name) THEN 1 ELSE 0 END AS has_permission,
 ph.parent AS parent,
 (SELECT string_agg(inherited.code, ',' ORDER BY inherited.code)
  FROM (SELECT DISTINCT r.code FROM user_roles_resolved ur
        JOIN roles r ON r.id = ur.role_id
        JOIN role_permissions rp ON rp.role_id = r.id
        JOIN permission_tree pt ON pt.id = rp.permission_id
        WHERE ur.user_id = u.id AND pt.name = ph.name) inherited) AS via_roles
FROM users u CROSS JOIN permission_hierarchy ph;
