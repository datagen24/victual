-- @owner: {{role:auth_owner}}
--
-- Writes down who the current transaction acts for (ADR-0063 decision 3). The establish_*
-- functions call it and no role may execute it, so its arguments are always read from stored rows.
CREATE OR REPLACE FUNCTION victual_auth.record(p_type TEXT, p_user_id INTEGER, p_subject_user_id INTEGER, p_service_account_id INTEGER,
	p_credential_id INTEGER, p_ceiling TEXT[], p_read_only BOOLEAN) RETURNS VOID
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $fn$
DECLARE
	v_xact_id XID8;
	v_written_by TEXT;
BEGIN
	-- Such a login passes every check that reads the principal, or can forge one. Recording it
	-- would report an enforcement that is not there.
	IF (SELECT rolsuper OR rolbypassrls FROM pg_roles WHERE rolname = session_user)
		OR has_table_privilege(session_user, 'victual_auth.principal_context', 'INSERT, UPDATE, DELETE, TRUNCATE') THEN
		RAISE EXCEPTION 'victual: the login % may not establish a principal', session_user USING ERRCODE = 'VC005',
			HINT = 'Connect the application as the login deploy/postgres/roles.sql makes for it.';
	END IF;

	v_xact_id := pg_current_xact_id();

	IF EXISTS (SELECT 1 FROM victual_auth.principal_context WHERE xact_id = v_xact_id) THEN
		RAISE EXCEPTION 'victual: this transaction already has a principal' USING ERRCODE = 'VC002';
	END IF;

	-- Its own rows only, so that no request waits for another's cleanup.
	DELETE FROM victual_auth.principal_context WHERE backend_pid = pg_backend_pid();

	INSERT INTO victual_auth.principal_context (xact_id, backend_pid, principal_type, user_id, subject_user_id, service_account_id,
		credential_id, ceiling_kind, ceiling, read_only)
	VALUES (v_xact_id, pg_backend_pid(), p_type, p_user_id, p_subject_user_id, p_service_account_id,
		p_credential_id, CASE WHEN p_ceiling IS NULL THEN 'none' ELSE 'leaves' END, p_ceiling, p_read_only);

	-- Inside a savepoint or an exception block the row carries the subtransaction's id. Rolling
	-- back to that savepoint would remove it and make room for another principal.
	SELECT xmin::TEXT INTO v_written_by FROM victual_auth.principal_context WHERE xact_id = v_xact_id;

	IF v_written_by <> (v_xact_id::TEXT::NUMERIC % 4294967296)::TEXT THEN
		RAISE EXCEPTION 'victual: a principal is established before the transaction''s first savepoint' USING ERRCODE = 'VC003';
	END IF;
END
$fn$;
