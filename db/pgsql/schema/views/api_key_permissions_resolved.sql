-- @depends: permission_tree
-- Only the key's selected permissions and their descendants. Both PHP and
-- the database intersect this set with the owner's current permissions.
CREATE OR REPLACE VIEW api_key_permissions_resolved AS
SELECT DISTINCT kp.api_key_id, pt.name AS permission_name
FROM api_key_permissions kp
JOIN permission_tree pt ON pt.id = kp.permission_id;
GRANT SELECT ON api_key_permissions_resolved TO {{role:auth_owner}};
