-- Convert existing static keys exactly once. Imports also need this backfill
-- because the importer disables triggers while it copies keys.
CREATE OR REPLACE FUNCTION service_account_seed() RETURNS VOID
LANGUAGE plpgsql AS $fn$
DECLARE
	mismatch TEXT;
BEGIN
	INSERT INTO victual_auth.package_versions (package, version, leaves)
	SELECT package, 1, leaves FROM victual_auth.package_versions WHERE version = 0
	ON CONFLICT DO NOTHING;

	SELECT t.key_type INTO mismatch
	FROM victual_auth.api_key_types t
	LEFT JOIN victual_auth.package_versions old ON old.package = t.package AND old.version = 0
	LEFT JOIN victual_auth.package_versions pinned ON pinned.package = t.package AND pinned.version = 1
	WHERE t.class = 'special' AND (old.leaves IS NULL OR pinned.leaves IS DISTINCT FROM old.leaves);
	IF FOUND THEN
		RAISE EXCEPTION 'Package version 1 differs from version 0 for %', mismatch USING ERRCODE = 'VP057';
	END IF;

	INSERT INTO victual_auth.service_accounts (name, builtin_package)
	SELECT package, package FROM victual_auth.api_key_types WHERE class = 'special'
	ON CONFLICT (builtin_package) DO NOTHING;

	-- Check each migrated key against the package its old entry point would
	-- have read. On a later run keep every explicit reassignment and revocation.
	WITH pins AS (
		INSERT INTO victual_auth.service_credentials (service_account_id, api_key_id, package, version, maximum_package, revoked_at)
		SELECT a.id, k.id, t.package, 1, t.package,
			CASE WHEN k.key_type = 'special-purpose-calendar-ical' AND NOT EXISTS (SELECT FROM users WHERE id = k.user_id)
				THEN now() END
		FROM api_keys k JOIN victual_auth.api_key_types t ON t.key_type = k.key_type AND t.class = 'special'
		JOIN victual_auth.service_accounts a ON a.builtin_package = t.package
		ON CONFLICT (api_key_id) DO NOTHING
		RETURNING *
	)
	SELECT k.id INTO mismatch
	FROM pins c JOIN api_keys k ON k.id = c.api_key_id
	JOIN victual_auth.api_key_types t ON t.key_type = k.key_type
	JOIN victual_auth.package_versions old ON old.package = t.package AND old.version = 0
	LEFT JOIN victual_auth.package_versions pinned ON pinned.package = c.package AND pinned.version = c.version
	WHERE pinned.leaves IS DISTINCT FROM old.leaves;
	IF FOUND THEN
		RAISE EXCEPTION 'Service credential changed access for key %', mismatch USING ERRCODE = 'VP057';
	END IF;
END
$fn$;
