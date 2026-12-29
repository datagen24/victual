-- @owner: {{role:events_owner}}
--
-- Records an integration event in the caller's transaction and returns its id (ADR-0063 decision 6).
-- The record_<area>_event() functions call it, each with its own area, and no other role may
-- execute it, so p_area is always the area that called.
CREATE OR REPLACE FUNCTION record_integration_event_core(p_area TEXT, p_type TEXT, p_version INTEGER, p_payload JSONB) RETURNS INTEGER
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $fn$
DECLARE
	v_registered victual_auth.event_types;
	v_id INTEGER;
BEGIN
	IF p_version IS NULL THEN
		RAISE EXCEPTION 'victual: the integration event % has no version', p_type USING ERRCODE = '22023';
	END IF;

	SELECT * INTO v_registered FROM victual_auth.event_types WHERE event_type = p_type;

	IF NOT FOUND OR p_version <> ALL (v_registered.versions) THEN
		RAISE EXCEPTION 'victual: version % of the integration event % is not registered', p_version, p_type USING ERRCODE = '22023',
			HINT = 'The migration that adds an event adds its row to victual_auth.event_types.';
	END IF;

	IF v_registered.area IS DISTINCT FROM p_area THEN
		RAISE EXCEPTION 'victual: the integration event % belongs to %, not to %', p_type, v_registered.area, p_area USING ERRCODE = '42501';
	END IF;

	-- A consumer reads named fields, and sets anything else aside as unreadable.
	IF jsonb_typeof(p_payload) IS DISTINCT FROM 'object' THEN
		RAISE EXCEPTION 'victual: the payload of the integration event % is not a JSON object', p_type USING ERRCODE = '22023';
	END IF;

	INSERT INTO public.outbox (event_type, event_version, payload) VALUES (p_type, p_version, p_payload::TEXT) RETURNING id INTO v_id;
	RETURN v_id;
END
$fn$;
