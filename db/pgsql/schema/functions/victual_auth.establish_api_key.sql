-- @owner: {{role:auth_owner}}
--
-- The transaction acts for the user of this key (ADR-0063 decision 2). Only a type users issue for
-- themselves is accepted: a special-purpose key would otherwise act with everything its owner may
-- do. A scoped key with no grants has an empty ceiling. NULL means full access.
CREATE OR REPLACE FUNCTION victual_auth.establish_api_key(p_api_key_id INTEGER) RETURNS VOID
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $fn$
DECLARE
	v_key RECORD;
BEGIN
	SELECT k.user_id, k.read_only <> 0 AS read_only,
		CASE WHEN k.scoped = 1 THEN ARRAY(
			SELECT p.permission_name FROM public.api_key_permissions_resolved p
			WHERE p.api_key_id = k.id ORDER BY p.permission_name
		) END AS ceiling
	INTO v_key
	FROM public.api_keys k
		JOIN public.users u ON u.id = k.user_id
		JOIN victual_auth.api_key_types t ON t.key_type = k.key_type AND t.class = 'user_issued'
	WHERE k.id = p_api_key_id AND k.expires > clock_timestamp() AND u.disabled_at IS NULL;

	IF NOT FOUND THEN
		RAISE EXCEPTION 'victual: no such valid API key' USING ERRCODE = 'VC004';
	END IF;

	PERFORM victual_auth.record('user_api_key', v_key.user_id, NULL, NULL, p_api_key_id, v_key.ceiling, v_key.read_only);
END
$fn$;
GRANT EXECUTE ON FUNCTION victual_auth.establish_api_key(INTEGER) TO {{role:app}};
