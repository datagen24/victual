-- Before the cut-over at 0322: 0320.
--
-- Plan 42's intentional-change list: each entry is a leaf and the direction it may change in.
CREATE OR REPLACE FUNCTION permission_catalog_intentional_changes()
RETURNS JSONB
LANGUAGE sql IMMUTABLE AS $fn$
	SELECT '[
		{"permission": "TASKS_DELETE", "change": "gained", "reason": "plan 42 answer 1: task delete moves to TASKS"},
		{"permission": "TASKS_DELETE", "change": "lost", "reason": "plan 42 answer 1: task delete leaves MASTER_DATA_EDIT"},
		{"permission": "SYSTEM_INFO_READ", "change": "lost", "reason": "plan 42 answer 3: system info environment fields need ADMIN"}
	]'::JSONB
$fn$;
