-- Before the cut-over at 0322: baseline, 0301.
CREATE OR REPLACE VIEW chores_execution_timeline AS
SELECT chore_id,
	tracked_time,
	(SELECT chores_log.tracked_time
		FROM chores_log
		WHERE chores_log.chore_id = cl.chore_id AND chores_log.undone = 0 AND chores_log.tracked_time < cl.tracked_time
		ORDER BY chores_log.tracked_time DESC
		LIMIT 1) AS tracked_time_before,
	trunc(EXTRACT(epoch FROM tracked_time::timestamp without time zone - ((SELECT chores_log.tracked_time
		FROM chores_log
		WHERE chores_log.chore_id = cl.chore_id AND chores_log.undone = 0 AND chores_log.tracked_time < cl.tracked_time
		ORDER BY chores_log.tracked_time DESC
		LIMIT 1))::timestamp without time zone) / 3600.0)::integer AS frequency_hours
FROM chores_log cl
WHERE undone = 0;
