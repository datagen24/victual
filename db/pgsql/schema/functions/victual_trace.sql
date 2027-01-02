-- @depends: victual_tracing
-- One trace line in the server log, as JSON, and nothing at all while tracing is off (ADR-0062
-- decision 3). A trigger calls it like this, so that nothing is evaluated for a line nobody asked for:
--
--   IF victual_tracing() THEN
--       PERFORM victual_trace(TG_NAME, 'enter', jsonb_build_object('op', TG_OP, 'table', TG_TABLE_NAME, 'id', NEW.id));
--   END IF;
--
-- p_event is enter, exit or note. p_detail names a row by its key. On a table that holds
-- credentials it holds nothing else.
CREATE OR REPLACE FUNCTION victual_trace(p_object TEXT, p_event TEXT, p_detail JSONB) RETURNS BOOLEAN
LANGUAGE plpgsql SECURITY INVOKER AS $$
BEGIN
	IF NOT public.victual_tracing() THEN
		RETURN false;
	END IF;

	RAISE LOG 'victual_trace %', json_build_object(
		'request_id', nullif(current_setting('victual.request_id', true), ''),
		'object', p_object,
		'event', p_event,
		'depth', pg_trigger_depth(),
		'txid', pg_current_xact_id_if_assigned(),
		'clock', clock_timestamp(),
		'detail', p_detail);

	RETURN true;
END;
$$;

GRANT EXECUTE ON FUNCTION victual_trace(TEXT, TEXT, JSONB) TO {{role:catalog_owner}};
