-- Plan 42 piece 12. Restore imports and upgrades use the same parent check.
CREATE OR REPLACE FUNCTION permission_service_seed() RETURNS VOID
LANGUAGE plpgsql AS $fn$
DECLARE
	admin_id INTEGER;
BEGIN
	SELECT id INTO admin_id FROM permission_hierarchy WHERE name = 'ADMIN';
	IF admin_id IS NULL THEN
		RAISE EXCEPTION 'Missing ADMIN parent for SERVICE_ACCOUNTS_MANAGE' USING ERRCODE = 'VP057';
	END IF;
	IF NOT EXISTS (SELECT FROM permission_hierarchy WHERE name = 'SERVICE_ACCOUNTS_MANAGE') THEN
		INSERT INTO permission_hierarchy (name, parent) VALUES ('SERVICE_ACCOUNTS_MANAGE', admin_id);
	ELSIF NOT EXISTS (SELECT FROM permission_hierarchy WHERE name = 'SERVICE_ACCOUNTS_MANAGE' AND parent = admin_id) THEN
		RAISE EXCEPTION 'SERVICE_ACCOUNTS_MANAGE must be under ADMIN' USING ERRCODE = 'VP057';
	END IF;
END
$fn$;
