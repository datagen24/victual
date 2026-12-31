-- @owner: {{role:auth_owner}}
-- A version is append-only. ServiceAccountsService checks the caller's grants
-- and expands catalog bundles before sending the resulting set here.
CREATE OR REPLACE FUNCTION victual_auth.add_package_version(p_package TEXT, p_version INTEGER, p_leaves TEXT[])
RETURNS VOID LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $fn$
DECLARE
	maximum TEXT[];
BEGIN
	PERFORM pg_advisory_xact_lock(334, 42);
	IF p_version < 1 OR p_package !~ '[^[:space:]]' OR array_ndims(p_leaves) IS DISTINCT FROM 1
		OR array_position(p_leaves, NULL) IS NOT NULL THEN
		RAISE EXCEPTION 'Invalid package version' USING ERRCODE = '23514';
	END IF;
	IF p_package LIKE 'special-key/%' THEN
		SELECT leaves INTO maximum FROM victual_auth.package_versions WHERE package = p_package AND version = 1;
		IF maximum IS NULL OR p_version = 1 OR NOT p_leaves <@ maximum
			OR (p_package = 'special-key/calendar-sharing' AND NOT 'CALENDAR_VIEW' = ANY (p_leaves)) THEN
			RAISE EXCEPTION 'Invalid service key package' USING ERRCODE = '23514';
		END IF;
	ELSIF EXISTS (
		WITH RECURSIVE management AS (
			SELECT id FROM public.permission_hierarchy WHERE name = 'LABELS_ADMIN'
			UNION
			SELECT h.id FROM public.permission_hierarchy h JOIN management m ON h.parent = m.id
		)
		SELECT FROM unnest(p_leaves) leaf
		LEFT JOIN public.permission_hierarchy p ON p.name = leaf
		WHERE p.id IS NULL OR p.id IN (SELECT id FROM management)
			OR leaf = 'ADMIN' OR leaf ~ '^(USERS?_|ROLES?_|GROUPS?_|API_KEYS_|OAUTH_|SERVICE_|CLIENTS?_|PERMISSIONS_|AUTH_AUDIT_|SYSTEM_INFO_)'
			OR (leaf NOT IN ('STOCK_PURCHASE', 'STOCK_CONSUME') AND EXISTS (
				SELECT FROM public.permission_hierarchy child WHERE child.parent = p.id))
	) THEN
		RAISE EXCEPTION 'Package contains an ineligible permission' USING ERRCODE = '23514';
	END IF;
	INSERT INTO victual_auth.package_versions (package, version, leaves) VALUES (p_package, p_version, p_leaves);
END
$fn$;
GRANT EXECUTE ON FUNCTION victual_auth.add_package_version(TEXT, INTEGER, TEXT[]) TO {{role:app}};
