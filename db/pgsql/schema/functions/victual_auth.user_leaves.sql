-- @owner: {{role:auth_owner}}
--
-- Every leaf a user holds, whoever is asking: the other side of ADR-0014's subset rule, for the
-- entry points that change users, roles and grants (ADR-0063 decision 4).
CREATE OR REPLACE FUNCTION victual_auth.user_leaves(p_user_id INTEGER) RETURNS SETOF TEXT
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $fn$
	SELECT permission_name FROM public.user_permissions_resolved WHERE user_id = p_user_id
$fn$;
GRANT EXECUTE ON FUNCTION victual_auth.user_leaves(INTEGER) TO {{role:access_owner}};
