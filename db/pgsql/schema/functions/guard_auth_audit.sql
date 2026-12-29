-- Keeps the authentication audit append-only (ADR-0067 decision 8): refuses every change of a row,
-- and the deletion of one younger than the retention period. The period is the one
-- victual_auth.purge_auth_audit() was given, and 365 days for any other statement.
--
-- In public and owned by the migrating role, unlike the purge: a restore leaves the functions of the
-- owner roles out, and could not create the trigger without this one.
CREATE OR REPLACE FUNCTION guard_auth_audit() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, pg_temp AS $fn$
DECLARE
	v_days INTEGER := coalesce(nullif(current_setting('victual.auth_audit_retention_days', true), '')::INTEGER, 365);
BEGIN
	IF TG_OP = 'UPDATE' THEN
		RAISE EXCEPTION 'victual: the authentication audit is append-only' USING ERRCODE = '42501';
	END IF;

	IF OLD.occurred_at >= now() - make_interval(days => v_days) THEN
		RAISE EXCEPTION 'victual: an authentication audit row younger than % days cannot be deleted', v_days USING ERRCODE = '42501';
	END IF;

	RETURN OLD;
END
$fn$;
