-- Plan 42 piece 11. An upgrade and a legacy import both need this seed.
CREATE OR REPLACE FUNCTION permission_group_seed()
RETURNS VOID
LANGUAGE plpgsql AS $fn$
DECLARE
	leaf TEXT;
	gate TEXT;
	gate_id INTEGER;
BEGIN
	FOR leaf, gate IN VALUES
		('GROUPS_READ', 'USERS_READ'),
		('GROUPS_CREATE', 'USERS_EDIT'),
		('GROUPS_UPDATE', 'USERS_EDIT'),
		('GROUPS_DELETE', 'USERS_EDIT'),
		('GROUP_MEMBERS_UPDATE', 'USERS_EDIT')
	LOOP
		SELECT id INTO gate_id FROM permission_hierarchy WHERE name = gate;
		IF gate_id IS NULL THEN
			RAISE EXCEPTION 'Missing parent % for %', gate, leaf USING ERRCODE = 'VP057';
		END IF;
		IF NOT EXISTS (SELECT FROM permission_hierarchy WHERE name = leaf) THEN
			INSERT INTO permission_hierarchy (name, parent) VALUES (leaf, gate_id);
		ELSIF NOT EXISTS (SELECT FROM permission_hierarchy WHERE name = leaf AND parent = gate_id) THEN
			RAISE EXCEPTION '% must be under %', leaf, gate USING ERRCODE = 'VP057';
		END IF;
	END LOOP;
END
$fn$;
