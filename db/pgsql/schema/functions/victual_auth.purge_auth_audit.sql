-- @owner: {{role:auth_owner}}
--
-- Deletes the authentication audit rows older than the given number of days and returns how many
-- there were (ADR-0067 decision 8). bin/victual-migrate calls it on every run with
-- AUTH_AUDIT_RETENTION_DAYS. The application's login may not, so nothing that reaches the
-- application can shorten the history.
CREATE OR REPLACE FUNCTION victual_auth.purge_auth_audit(p_days INTEGER) RETURNS BIGINT
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $fn$
DECLARE
	v_deleted BIGINT;
BEGIN
	IF p_days IS NULL OR p_days < 1 THEN
		RAISE EXCEPTION 'victual: the audit retention must be at least one day' USING ERRCODE = '22023';
	END IF;

	PERFORM set_config('victual.auth_audit_retention_days', p_days::TEXT, true);
	DELETE FROM victual_auth.auth_audit WHERE occurred_at < now() - make_interval(days => p_days);
	GET DIAGNOSTICS v_deleted = ROW_COUNT;
	PERFORM set_config('victual.auth_audit_retention_days', '', true);

	RETURN v_deleted;
END
$fn$;
GRANT EXECUTE ON FUNCTION victual_auth.purge_auth_audit(INTEGER) TO {{role:migrate}};
