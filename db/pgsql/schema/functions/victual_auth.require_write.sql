-- @owner: {{role:auth_owner}}
--
-- The first line of a function that writes: refuses a read-only credential and a missing leaf, and
-- returns the principal for the write to name (ADR-0063 decision 4).
CREATE OR REPLACE FUNCTION victual_auth.require_write(p_leaf TEXT) RETURNS victual_auth.principal_context
LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $fn$
DECLARE
	v_principal victual_auth.principal_context := victual_auth.current_principal();
BEGIN
	IF v_principal.read_only THEN
		RAISE EXCEPTION 'victual: a read-only credential cannot write' USING ERRCODE = '42501';
	END IF;

	IF victual_auth.holds(p_leaf) IS NOT TRUE THEN
		RAISE EXCEPTION 'victual: % is not held', p_leaf USING ERRCODE = '42501';
	END IF;

	RETURN v_principal;
END
$fn$;
GRANT EXECUTE ON FUNCTION victual_auth.require_write(TEXT) TO {{role:access_owner}}, {{role:stock_owner}}, {{role:household_owner}},
	{{role:catalog_owner}}, {{role:labels_owner}};
