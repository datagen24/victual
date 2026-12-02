-- Run as the migrating role after the probes: drop a SECURITY DEFINER function and create it
-- again with no REVOKE and no GRANT, as a careless reapply of a source file would.
\set ON_ERROR_STOP on
DROP FUNCTION public.add_note(TEXT);
CREATE FUNCTION public.add_note(p_body TEXT) RETURNS INTEGER
LANGUAGE sql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$ SELECT 0 $$;
