-- @owner: {{role:auth_owner}}
--
-- The transaction acts for a special-purpose key: the leaves of its type's package version 0 and no
-- user's permissions (ADR-0063 decision 2). The key's owner is recorded as the subject only.
--
-- A label key is also refused when what LabelWorkerCredentialService::Authenticate() checks beside
-- the key no longer holds: it was rotated away, its pairing ended, or its worker was deactivated.
CREATE OR REPLACE FUNCTION victual_auth.establish_special_key(p_api_key_id INTEGER) RETURNS VOID
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $fn$
DECLARE
	v_key RECORD;
BEGIN
	SELECT k.user_id, p.leaves INTO v_key
	FROM public.api_keys k
		JOIN public.users u ON u.id = k.user_id
		JOIN victual_auth.api_key_types t ON t.key_type = k.key_type AND t.class = 'special'
		JOIN victual_auth.package_versions p ON p.package = t.package AND p.version = 0
		LEFT JOIN public.label_worker_credentials c ON c.api_key_id = k.id
		LEFT JOIN public.label_workers w ON w.id = c.worker_id
		LEFT JOIN public.label_worker_sessions s ON s.id = c.session_id
	WHERE k.id = p_api_key_id AND k.expires > clock_timestamp() AND u.disabled_at IS NULL
		AND (c.api_key_id IS NULL OR (c.consumed_at IS NULL AND w.active = 1
			AND (c.session_id IS NULL OR (s.revoked_at IS NULL AND s.expires_at > clock_timestamp()))));

	IF NOT FOUND THEN
		RAISE EXCEPTION 'victual: no such valid special-purpose key' USING ERRCODE = 'VC004';
	END IF;

	PERFORM victual_auth.record('special_key', NULL, v_key.user_id, NULL, p_api_key_id, v_key.leaves, false);
END
$fn$;
GRANT EXECUTE ON FUNCTION victual_auth.establish_special_key(INTEGER) TO {{role:app}};
