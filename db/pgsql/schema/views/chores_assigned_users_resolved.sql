-- Before the cut-over at 0322: baseline, 0301.
CREATE OR REPLACE VIEW chores_assigned_users_resolved AS
SELECT
	c.id AS chore_id,
	u.id AS user_id
FROM chores c
JOIN users u
	ON ',' || c.assignment_config || ',' LIKE '%,' || CAST(u.id AS TEXT) || ',%'
WHERE c.active = 1;
