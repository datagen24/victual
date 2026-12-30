-- Issue #1164. History facts for each chore, including inactive chores without a current schedule.
-- @depends: chores_current, chores_execution_average_frequency
CREATE OR REPLACE VIEW chores_details WITH (security_invoker = true) AS
SELECT c.id,
	history.last_tracked,
	history.tracked_count,
	actor.last_done_by_user_id,
	current_chore.next_estimated_execution_time,
	frequency.average_frequency_hours AS average_execution_frequency_hours
FROM chores c
CROSS JOIN LATERAL (
	SELECT MAX(l.tracked_time) AS last_tracked, COUNT(*) AS tracked_count
	FROM chores_log l
	WHERE l.chore_id = c.id AND l.undone = 0 AND l.skipped = 0
) history
LEFT JOIN LATERAL (
	-- The actor lookup has no tie break and also considers live skips at this timestamp.
	-- PHP's loose match allowed user id 0 when the matched row's actor was NULL.
	SELECT COALESCE(l.done_by_user_id, 0) AS last_done_by_user_id
	FROM chores_log l
	WHERE l.chore_id = c.id AND l.tracked_time = history.last_tracked AND l.undone = 0
	LIMIT 1
) actor ON true
LEFT JOIN chores_current current_chore ON current_chore.chore_id = c.id
LEFT JOIN chores_execution_average_frequency frequency ON frequency.chore_id = c.id;
