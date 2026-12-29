-- @owner: {{role:auth_owner}}
--
-- Whether the current principal holds a leaf (ADR-0063 decision 4): the same answer as looking for
-- it in effective_leaves(). That reads user_permissions_resolved, which expands the whole
-- permission tree, about 4 ms a call. A page asks some thirty times, so this looks the other way,
-- from the leaf up to the few permissions that include it.
CREATE OR REPLACE FUNCTION victual_auth.holds(p_leaf TEXT) RETURNS BOOLEAN
LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $fn$
DECLARE
	v_principal victual_auth.principal_context := victual_auth.current_principal();
BEGIN
	IF v_principal.ceiling_kind = 'leaves' AND (p_leaf = ANY (v_principal.ceiling)) IS NOT TRUE THEN
		RETURN false;
	END IF;

	IF v_principal.principal_type IN ('service', 'special_key') THEN
		RETURN true;
	END IF;

	RETURN EXISTS (
		WITH RECURSIVE including AS (
			SELECT id, parent FROM public.permission_hierarchy WHERE name = p_leaf
			UNION
			SELECT h.id, h.parent FROM public.permission_hierarchy h JOIN including i ON h.id = i.parent
		)
		SELECT 1 FROM including i
		WHERE EXISTS (SELECT 1 FROM public.user_permissions g WHERE g.user_id = v_principal.user_id AND g.permission_id = i.id)
			OR EXISTS (SELECT 1 FROM public.user_roles r JOIN public.role_permissions g ON g.role_id = r.role_id
				WHERE r.user_id = v_principal.user_id AND g.permission_id = i.id)
	);
END
$fn$;
GRANT EXECUTE ON FUNCTION victual_auth.holds(TEXT) TO {{role:app}}, {{role:access_owner}}, {{role:stock_owner}}, {{role:household_owner}},
	{{role:catalog_owner}}, {{role:labels_owner}};
