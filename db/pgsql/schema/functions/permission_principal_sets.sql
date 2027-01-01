-- Before the cut-over at 0322: 0320.
--
-- Every principal's resolved permission set. A principal with no permission still has one
-- row, with permission_name NULL, so a principal is never missing from a comparison.
-- Users read user_permissions_resolved, the view every permission check reads. A role is
-- its grants expanded through permission_tree. Only user-issued keys carry
-- their owner's set, subject to the key's permission ceiling. The service cases compare fixed leaves, including
-- version zero before migration 0334 creates the first built-in accounts.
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
	JOIN victual_auth.api_key_types t ON t.key_type = k.key_type AND t.class = 'user_issued'
	LEFT JOIN users u ON u.id = k.user_id
	LEFT JOIN user_permissions_resolved upr ON upr.user_id = k.user_id
		AND (k.scoped = 0 OR EXISTS (
			SELECT FROM api_key_permissions_resolved p
			WHERE p.api_key_id = k.id AND p.permission_name = upr.permission_name
		))
	UNION ALL
	SELECT 'service_key', k.id, k.key_type, grants.leaf
	FROM api_keys k
	JOIN victual_auth.api_key_types t ON t.key_type = k.key_type AND t.class = 'special'
	LEFT JOIN victual_auth.service_accounts a ON a.builtin_package = t.package
	LEFT JOIN victual_auth.service_credentials c ON c.api_key_id = k.id
	LEFT JOIN victual_auth.package_versions p ON p.package = t.package
		AND p.version = CASE WHEN a.id IS NULL THEN 0 ELSE c.version END
	LEFT JOIN LATERAL unnest(p.leaves) grants(leaf) ON true
	UNION ALL
	SELECT 'service_credential', c.id, a.name, grants.leaf
	FROM victual_auth.service_credentials c JOIN victual_auth.service_accounts a ON a.id = c.service_account_id
	JOIN victual_auth.package_versions p ON p.package = c.package AND p.version = c.version
	LEFT JOIN LATERAL unnest(p.leaves) grants(leaf) ON true
	WHERE c.api_key_id IS NULL
$fn$;
