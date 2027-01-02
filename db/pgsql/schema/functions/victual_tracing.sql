-- Whether this transaction is traced (ADR-0062 decision 3). The host switches it on for one
-- transaction at a time. A trace point asks this first, so that one that is off builds nothing.
CREATE OR REPLACE FUNCTION victual_tracing() RETURNS BOOLEAN LANGUAGE sql STABLE AS $$
	SELECT coalesce(current_setting('victual.trace', true), '') = 'on'
$$;

GRANT EXECUTE ON FUNCTION victual_tracing() TO {{role:catalog_owner}};
