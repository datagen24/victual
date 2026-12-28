-- Before the cut-over at 0322: 0320.
--
-- The permission that gated each new leaf's operation before the leaf existed, where it is not
-- the leaf's nearest pre-existing ancestor. JSON null means no permission: every
-- authenticated caller could perform the operation.
CREATE OR REPLACE FUNCTION permission_catalog_gates()
RETURNS JSONB
LANGUAGE sql IMMUTABLE AS $fn$
	SELECT '{
		"TASKS_DELETE": "MASTER_DATA_EDIT",
		"USERFIELDS_READ": null,
		"USERENTITIES_READ": null,
		"SYSTEM_INFO_READ": null
	}'::JSONB
$fn$;
