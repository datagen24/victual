-- @owner: {{role:auth_owner}}
-- Both classic keys and verified service tokens identify a stored credential.
-- No user, including the administrator who issued it, contributes permissions.
CREATE OR REPLACE FUNCTION victual_auth.establish_service(p_credential_id INTEGER) RETURNS VOID
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $fn$
DECLARE
	v_service RECORD;
BEGIN
	SELECT a.id, p.leaves INTO v_service
	FROM victual_auth.service_credentials c
	JOIN victual_auth.service_accounts a ON a.id = c.service_account_id
	JOIN victual_auth.package_versions p ON p.package = c.package AND p.version = c.version
	LEFT JOIN victual_auth.retired_package_versions r ON r.package = c.package AND r.version = c.version
	LEFT JOIN public.api_keys k ON k.id = c.api_key_id
	LEFT JOIN victual_auth.api_key_types t ON t.key_type = k.key_type AND t.class = 'special'
	LEFT JOIN public.label_worker_credentials w ON w.api_key_id = k.id
	LEFT JOIN public.label_workers worker ON worker.id = coalesce(w.worker_id, c.worker_id)
	LEFT JOIN public.label_worker_sessions s ON s.id = w.session_id
	WHERE c.id = p_credential_id AND c.revoked_at IS NULL AND a.revoked_at IS NULL AND r.package IS NULL
		AND (c.api_key_id IS NULL OR (
			t.package = c.maximum_package AND k.expires > clock_timestamp()
			-- The feed still has a data subject. A label key outlives its provisioner.
			AND (k.key_type <> 'special-purpose-calendar-ical' OR EXISTS (
				SELECT FROM public.users u WHERE u.id = k.user_id AND u.disabled_at IS NULL))))
		AND (c.worker_id IS NULL OR worker.active = 1)
		AND (w.api_key_id IS NULL OR (w.consumed_at IS NULL AND worker.active = 1
			AND (w.session_id IS NULL OR (s.revoked_at IS NULL AND s.expires_at > clock_timestamp()))));

	IF NOT FOUND THEN
		RAISE EXCEPTION 'victual: no such valid service credential' USING ERRCODE = 'VC004';
	END IF;

	PERFORM victual_auth.record('service', NULL, NULL, v_service.id, p_credential_id, v_service.leaves, false);
END
$fn$;
GRANT EXECUTE ON FUNCTION victual_auth.establish_service(INTEGER) TO {{role:app}};
