-- @owner: {{role:auth_owner}}
--
-- Who the current transaction acts for: the only reader of the context (ADR-0063 decision 4). With
-- no principal it raises VC001. It falls back to no user and to no setting.
CREATE OR REPLACE FUNCTION victual_auth.current_principal() RETURNS victual_auth.principal_context
LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $fn$
DECLARE
	v_principal victual_auth.principal_context;
BEGIN
	SELECT * INTO v_principal FROM victual_auth.principal_context
	WHERE xact_id = pg_current_xact_id_if_assigned() AND backend_pid = pg_backend_pid();

	IF NOT FOUND THEN
		RAISE EXCEPTION 'victual: this transaction has no principal' USING ERRCODE = 'VC001';
	END IF;

	RETURN v_principal;
END
$fn$;
GRANT EXECUTE ON FUNCTION victual_auth.current_principal() TO {{role:app}}, {{role:access_owner}}, {{role:stock_owner}}, {{role:household_owner}},
	{{role:catalog_owner}}, {{role:labels_owner}};
