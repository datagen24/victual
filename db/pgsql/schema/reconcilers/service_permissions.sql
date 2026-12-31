-- @depends: group_permissions, permission_snapshot_record, permission_service_seed, service_account_seed, permission_upgrade_assert
-- The service migration compares each static pin against its existing machine
-- package. Compare every user, role and key across the new management leaf too.
DO $do$
DECLARE
	before_upgrade JSONB := permission_snapshot_record();
BEGIN
	PERFORM service_account_seed();
	PERFORM permission_service_seed();
	PERFORM permission_upgrade_assert(before_upgrade, '{}'::JSONB, '[]'::JSONB, 'migration 0334');
END
$do$;
