-- @owner: {{role:events_owner}}
--
-- Records an integration event of the household area (ADR-0063 decision 6). Only that area's owner may
-- execute it, which is how the database knows the area. The six record_<area>_event.sql files are
-- the same but for the area.
CREATE OR REPLACE FUNCTION record_household_event(p_type TEXT, p_version INTEGER, p_payload JSONB) RETURNS INTEGER
LANGUAGE sql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $fn$
	SELECT public.record_integration_event_core('household', p_type, p_version, p_payload)
$fn$;

GRANT EXECUTE ON FUNCTION record_household_event(TEXT, INTEGER, JSONB) TO {{role:household_owner}};
