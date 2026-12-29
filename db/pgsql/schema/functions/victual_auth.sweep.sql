-- @owner: {{role:auth_owner}}
--
-- Removes the rows of transactions that have ended and returns how many there were (ADR-0063
-- decision 3). record() removes its own backend's; these are left by backends that are gone.
--
-- A row whose transaction this server has not reached yet came with a restored dump. It goes too,
-- before the server hands out that id.
CREATE OR REPLACE FUNCTION victual_auth.sweep() RETURNS BIGINT
LANGUAGE sql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $fn$
	WITH gone AS (
		DELETE FROM victual_auth.principal_context
		WHERE xact_id < pg_snapshot_xmin(pg_current_snapshot())
			OR (xact_id >= pg_snapshot_xmax(pg_current_snapshot()) AND xact_id IS DISTINCT FROM pg_current_xact_id_if_assigned())
		RETURNING 1
	)
	SELECT count(*) FROM gone
$fn$;
GRANT EXECUTE ON FUNCTION victual_auth.sweep() TO {{role:app}}, {{role:migrate}};
