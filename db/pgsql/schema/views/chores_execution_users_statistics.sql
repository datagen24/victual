-- Before the cut-over at 0322: baseline, 0301.
-- @depends: chores_assigned_users_resolved
--
-- NOTE for reviewers: COUNT(1) is PostgreSQL BIGINT, not INTEGER like in SQLite. Cast back
-- to INTEGER so execution_count keeps serialising as a plain JSON integer.
CREATE OR REPLACE VIEW chores_execution_users_statistics AS
SELECT
	c.id AS id, -- Dummy, LessQL needs an id column
	c.id AS chore_id,
	caur.user_id AS user_id,
	CAST((SELECT COUNT(1) FROM chores_log WHERE chore_id = c.id AND done_by_user_id = caur.user_id AND undone = 0) AS INTEGER) AS execution_count
FROM chores c
JOIN chores_assigned_users_resolved caur
	ON c.id = caur.chore_id
GROUP BY c.id, caur.user_id;
