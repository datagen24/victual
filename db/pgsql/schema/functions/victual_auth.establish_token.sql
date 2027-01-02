-- @owner: {{role:auth_owner}}
--
-- ADR-0063 decision 2. The host verified the token and its subject. It supplies
-- the grant reference, scopes and route family, never a user or permission list.
CREATE OR REPLACE FUNCTION victual_auth.establish_token(p_grant_id INTEGER, p_scopes TEXT[], p_profile TEXT DEFAULT 'standard') RETURNS VOID
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $fn$
DECLARE
	v_grant RECORD;
	v_leaves TEXT[];
	v_read_only BOOLEAN;
BEGIN
	-- The host removes issuer-specific scopes before calling. An empty scope
	-- list is valid and grants nothing. A NULL ceiling would mean unlimited.
	IF p_profile IS NULL OR p_profile NOT IN ('standard', 'medications', 'files', 'labels', 'system')
		OR p_scopes IS NULL OR array_ndims(p_scopes) > 1
		OR EXISTS (
			SELECT FROM unnest(p_scopes) AS requested(scope_name)
			WHERE requested.scope_name IS DISTINCT FROM 'victual:read.all'
				AND NOT EXISTS (SELECT FROM victual_auth.oauth_scope_permissions s WHERE s.scope_name = requested.scope_name)
		) THEN
		RAISE EXCEPTION 'victual: no such valid token grant' USING ERRCODE = 'VC004';
	END IF;

	SELECT g.user_id, g.scope_ceiling INTO v_grant
	FROM public.oauth_grants g
	JOIN public.users u ON u.id = g.user_id
	JOIN public.oauth_clients c ON c.id = g.oauth_client_id
	WHERE g.id = p_grant_id AND g.revoked_at IS NULL
		AND u.kind = 'human' AND u.disabled_at IS NULL AND c.registration_active
		AND NOT EXISTS (SELECT FROM victual_auth.service_credentials sc WHERE sc.client_id = c.client_id)
		AND EXISTS (
			SELECT FROM public.user_identities i
			WHERE i.user_id = g.user_id AND NOT EXISTS (
				SELECT FROM victual_auth.service_credentials sc WHERE sc.issuer = i.issuer AND sc.subject = i.subject
			)
		);

	IF NOT FOUND THEN
		RAISE EXCEPTION 'victual: no such valid token grant' USING ERRCODE = 'VC004';
	END IF;

	-- Expand read.all on both sides before intersecting. The route restricts
	-- the leaves, but read_only always describes the intersected scopes.
	WITH permitted AS (
		SELECT s.* FROM victual_auth.oauth_scope_permissions s
		WHERE (s.scope_name = ANY(p_scopes) OR
			(s.scope_name IN ('victual:read.base', 'victual:read.medications') AND 'victual:read.all' = ANY(p_scopes)))
			AND (s.scope_name = ANY(v_grant.scope_ceiling) OR
			(s.scope_name IN ('victual:read.base', 'victual:read.medications') AND 'victual:read.all' = ANY(v_grant.scope_ceiling)))
	)
	SELECT ARRAY(
		SELECT DISTINCT leaf FROM permitted p
		CROSS JOIN LATERAL unnest(CASE p_profile
			WHEN 'standard' THEN p.standard
			WHEN 'medications' THEN p.medications
			WHEN 'files' THEN p.files
			WHEN 'labels' THEN p.labels
			ELSE ARRAY[]::TEXT[]
		END) AS permissions(leaf)
		ORDER BY leaf
	), NOT EXISTS (SELECT FROM permitted WHERE write_scope)
	INTO v_leaves, v_read_only;

	PERFORM victual_auth.record('user_token', v_grant.user_id, NULL, NULL, p_grant_id, v_leaves, v_read_only);
END
$fn$;
GRANT EXECUTE ON FUNCTION victual_auth.establish_token(INTEGER, TEXT[], TEXT) TO {{role:app}};
