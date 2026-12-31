-- @depends: user_permissions_resolved, permission_snapshot_record, permission_group_seed, permission_upgrade_assert
-- The numbered migration cannot use managed views or functions. Compare every
-- user, role and key in the release transaction once the resolver is in place.
-- Each new leaf takes its parent's gate. No change to existing access is allowed.
DO $do$
DECLARE
	before_upgrade JSONB := permission_snapshot_record();
BEGIN
	PERFORM permission_group_seed();
	PERFORM permission_upgrade_assert(before_upgrade, '{}'::JSONB, '[]'::JSONB, 'migration 0333');
END
$do$;
