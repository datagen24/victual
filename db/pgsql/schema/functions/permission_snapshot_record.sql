-- Before the cut-over at 0322: 0320.
--
-- Records the "before" side and returns it as one JSONB value: the principals, what each
-- holds, and the names the tree has. kinds limits the principals recorded; the importer
-- passes users and keys only, because the roles a legacy import leaves behind are the
-- target's, emptied by the import, and not the source's.
--
-- No temporary table holds the snapshot. deploy/postgres/roles.sql revokes ALL on the
-- database from PUBLIC, TEMPORARY included, so the roles migrations run as cannot create
-- one (the rule migration 0304 states). The caller keeps the value and hands it to
-- permission_upgrade_assert(); both run inside one transaction, so a refusal still rolls
-- back the whole change.
CREATE OR REPLACE FUNCTION permission_snapshot_record(kinds TEXT[] DEFAULT ARRAY['user', 'role', 'api_key', 'service_key', 'service_credential'])
RETURNS JSONB
LANGUAGE sql STABLE AS $fn$
	WITH s AS (SELECT * FROM permission_principal_sets() WHERE principal_kind = ANY (kinds))
	SELECT jsonb_build_object(
		'principals', COALESCE((
			-- A key left by a deleted user had no access, even to open reads. Keep
			-- it in the comparison so acquiring an owner is a detectable gain.
			SELECT jsonb_agg(DISTINCT jsonb_build_object('kind', s.principal_kind, 'id', s.principal_id, 'label', s.principal_label,
				'owner_missing', s.principal_kind = 'api_key' AND NOT EXISTS (
					SELECT FROM api_keys k JOIN users u ON u.id = k.user_id WHERE k.id = s.principal_id)))
			FROM s), '[]'::JSONB),
		'held', COALESCE((
			SELECT jsonb_agg(DISTINCT jsonb_build_object('kind', s.principal_kind, 'id', s.principal_id, 'name', s.permission_name))
			FROM s WHERE s.permission_name IS NOT NULL), '[]'::JSONB),
		'names', COALESCE((SELECT jsonb_agg(ph.name ORDER BY ph.name) FROM permission_hierarchy ph), '[]'::JSONB)
	)
$fn$;
