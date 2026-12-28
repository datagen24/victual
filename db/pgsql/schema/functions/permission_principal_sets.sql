-- Before the cut-over at 0322: 0320.
--
-- Every principal's resolved permission set. A principal with no permission still has one
-- row, with permission_name NULL, so a principal is never missing from a comparison.
-- Users read user_permissions_resolved, the view every permission check reads. A role is
-- its grants expanded through permission_tree. An API key carries its owner's set.
CREATE OR REPLACE FUNCTION permission_principal_sets()
RETURNS TABLE (principal_kind TEXT, principal_id INTEGER, principal_label TEXT, permission_name TEXT)
LANGUAGE sql STABLE AS $fn$
	SELECT 'user', u.id, u.username, upr.permission_name
	FROM users u LEFT JOIN user_permissions_resolved upr ON upr.user_id = u.id
	UNION ALL
	SELECT 'role', r.id, r.code, rs.name
	FROM roles r
	LEFT JOIN (
		SELECT DISTINCT rp.role_id, pt.name
		FROM role_permissions rp JOIN permission_tree pt ON pt.id = rp.permission_id
	) rs ON rs.role_id = r.id
	UNION ALL
	SELECT 'api_key', k.id, 'key ' || k.id || ' (' || k.key_type || ') of ' || COALESCE(u.username, 'missing user ' || k.user_id), upr.permission_name
	FROM api_keys k
	LEFT JOIN users u ON u.id = k.user_id
	LEFT JOIN user_permissions_resolved upr ON upr.user_id = k.user_id
$fn$;
