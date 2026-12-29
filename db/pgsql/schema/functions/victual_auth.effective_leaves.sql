-- @owner: {{role:auth_owner}}
--
-- What the current principal may do, worked out on each call so that a permission taken away counts
-- at once (ADR-0063 decision 4): a user's leaves within the credential's ceiling, or, for a service
-- or a special-purpose key, the ceiling alone.
CREATE OR REPLACE FUNCTION victual_auth.effective_leaves() RETURNS SETOF TEXT
LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $fn$
DECLARE
	v_principal victual_auth.principal_context := victual_auth.current_principal();
BEGIN
	IF v_principal.principal_type IN ('service', 'special_key') THEN
		RETURN QUERY SELECT unnest(v_principal.ceiling);
	ELSE
		RETURN QUERY SELECT permission_name FROM public.user_permissions_resolved
			WHERE user_id = v_principal.user_id AND (v_principal.ceiling_kind = 'none' OR permission_name = ANY (v_principal.ceiling));
	END IF;
END
$fn$;
GRANT EXECUTE ON FUNCTION victual_auth.effective_leaves() TO {{role:app}}, {{role:access_owner}}, {{role:stock_owner}}, {{role:household_owner}},
	{{role:catalog_owner}}, {{role:labels_owner}};
