-- Before the cut-over at 0322: 0320.
--
-- The seed. Idempotent, because DatabaseImporter calls it again after every legacy import,
-- when the frozen source has replaced permission_hierarchy and emptied role_permissions.
CREATE OR REPLACE FUNCTION permission_catalog_seed()
RETURNS VOID
LANGUAGE plpgsql AS $fn$
DECLARE
	problem TEXT;
BEGIN
	-- LABELS_ADMIN first (ordinal 1), because it is the one new parent; every other parent exists.
	INSERT INTO permission_hierarchy (name, parent)
	SELECT c.name, p.id
	FROM permission_catalog_leaves() c JOIN permission_hierarchy p ON p.name = c.parent
	WHERE c.ordinal = 1 AND NOT EXISTS (SELECT 1 FROM permission_hierarchy e WHERE e.name = c.name);
	INSERT INTO permission_hierarchy (name, parent)
	SELECT c.name, p.id
	FROM permission_catalog_leaves() c JOIN permission_hierarchy p ON p.name = c.parent
	WHERE c.ordinal > 1 AND NOT EXISTS (SELECT 1 FROM permission_hierarchy e WHERE e.name = c.name)
	ORDER BY c.ordinal;

	-- Every leaf must now sit exactly where the catalog puts it. A missing parent, or a row of
	-- the same name under another parent, is a tree this migration does not understand.
	SELECT string_agg(format('%s (expected under %s, found under %s)', c.name, c.parent, COALESCE(pp.name, 'nothing')), '; ' ORDER BY c.ordinal)
	INTO problem
	FROM permission_catalog_leaves() c
	LEFT JOIN permission_hierarchy ph ON ph.name = c.name
	LEFT JOIN permission_hierarchy pp ON pp.id = ph.parent
	WHERE pp.name IS DISTINCT FROM c.parent;
	IF problem IS NOT NULL THEN
		RAISE EXCEPTION 'permission_catalog_seed: the tree does not match the catalog: %', problem USING ERRCODE = 'VP057';
	END IF;

	-- The household manager (plan 42): the Adult role's grants plus MASTER_DATA_EDIT.
	INSERT INTO roles (code, name, description, builtin)
	VALUES ('HOUSEHOLD_MANAGER', 'Household manager', 'Runs the household''s data without administering accounts or infrastructure', 1)
	ON CONFLICT DO NOTHING;
	IF NOT EXISTS (SELECT 1 FROM roles WHERE code = 'HOUSEHOLD_MANAGER' AND builtin = 1) THEN
		RAISE NOTICE 'permission_catalog_seed: a role already uses the code HOUSEHOLD_MANAGER or the name "Household manager"; the built-in household manager role was not created';
	END IF;
	INSERT INTO role_permissions (role_id, permission_id)
	SELECT r.id, p.id FROM roles r CROSS JOIN permission_hierarchy p
	WHERE r.code = 'HOUSEHOLD_MANAGER' AND r.builtin = 1
	AND p.name IN ('STOCK', 'SHOPPINGLIST', 'RECIPES', 'RECIPES_MEALPLAN', 'CHORES', 'TASKS', 'BATTERIES', 'EQUIPMENT', 'CALENDAR', 'USERS_READ', 'USERS_EDIT_SELF', 'MASTER_DATA_EDIT')
	ON CONFLICT DO NOTHING;

	-- The open reads: every user and every role, the household manager included.
	INSERT INTO user_permissions (user_id, permission_id)
	SELECT u.id, p.id FROM users u CROSS JOIN permission_hierarchy p
	WHERE p.name IN ('USERFIELDS_READ', 'USERENTITIES_READ')
	AND NOT EXISTS (SELECT 1 FROM user_permissions up WHERE up.user_id = u.id AND up.permission_id = p.id);
	INSERT INTO role_permissions (role_id, permission_id)
	SELECT r.id, p.id FROM roles r CROSS JOIN permission_hierarchy p
	WHERE p.name IN ('USERFIELDS_READ', 'USERENTITIES_READ')
	ON CONFLICT DO NOTHING;
END
$fn$;
