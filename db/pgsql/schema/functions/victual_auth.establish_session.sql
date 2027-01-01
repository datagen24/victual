-- @owner: {{role:auth_owner}}
--
-- The transaction acts for the user of this session (ADR-0063 decision 2).
CREATE OR REPLACE FUNCTION victual_auth.establish_session(p_session_id INTEGER) RETURNS VOID
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $fn$
DECLARE
	v_user_id INTEGER;
BEGIN
	SELECT s.user_id INTO v_user_id
	FROM public.sessions s JOIN public.users u ON u.id = s.user_id
	WHERE s.id = p_session_id AND s.expires > clock_timestamp() AND u.disabled_at IS NULL AND u.kind = 'human';

	IF NOT FOUND THEN
		RAISE EXCEPTION 'victual: no such valid session' USING ERRCODE = 'VC004';
	END IF;

	PERFORM victual_auth.record('user_session', v_user_id, NULL, NULL, p_session_id, NULL, false);
END
$fn$;
GRANT EXECUTE ON FUNCTION victual_auth.establish_session(INTEGER) TO {{role:app}};
