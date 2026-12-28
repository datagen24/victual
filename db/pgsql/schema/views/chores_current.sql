-- Before the cut-over at 0322: baseline, 0289, 0301.
-- @depends: chores_execution_average_frequency, victual_local_to_instant
CREATE OR REPLACE VIEW chores_current AS
SELECT chore_id AS id,
	chore_id,
	chore_name,
	last_tracked_time,
	CASE
		WHEN rollover = 1 AND date_trunc('second', CURRENT_TIMESTAMP) > next_estimated_execution_time THEN
		CASE
			WHEN COALESCE(track_date_only::integer, 0) = 1 THEN victual_local_to_instant((to_char(CURRENT_TIMESTAMP, 'YYYY-MM-DD') || ' 23:59:59')::timestamp without time zone, current_setting('TimeZone'), false)
			ELSE victual_local_to_instant(((to_char(CURRENT_TIMESTAMP, 'YYYY-MM-DD') || ' ') || to_char(next_estimated_execution_time, 'HH24:MI:SS'))::timestamp without time zone, current_setting('TimeZone'), false)
		END
		ELSE
		CASE
			WHEN COALESCE(track_date_only::integer, 0) = 1 THEN victual_local_to_instant((to_char(next_estimated_execution_time, 'YYYY-MM-DD') || ' 23:59:59')::timestamp without time zone, current_setting('TimeZone'), false)
			ELSE next_estimated_execution_time
		END
	END AS next_estimated_execution_time,
	track_date_only,
	next_execution_assigned_to_user_id,
	CASE WHEN rescheduled_date IS NOT NULL THEN 1 ELSE 0 END AS is_rescheduled,
	CASE WHEN rescheduled_next_execution_assigned_to_user_id IS NOT NULL THEN 1 ELSE 0 END AS is_reassigned
FROM (SELECT h.id AS chore_id,
		h.name AS chore_name,
		max(l.tracked_time) AS last_tracked_time,
		CASE
			WHEN h.rescheduled_date IS NOT NULL THEN h.rescheduled_date
			ELSE
			CASE
				WHEN max(l.tracked_time) IS NULL AND h.period_type <> 'manually' THEN h.start_date
				ELSE
				CASE h.period_type
					WHEN 'manually' THEN NULL::timestamptz
					WHEN 'hourly' THEN max(l.tracked_time) + ((h.period_interval::text || ' hour')::interval)
					WHEN 'daily' THEN victual_local_to_instant(((to_char(max(l.tracked_time) + ((h.period_interval::text || ' days')::interval), 'YYYY-MM-DD') || ' ') || to_char(h.start_date, 'HH24:MI:SS'))::timestamp without time zone, current_setting('TimeZone'), false)
					WHEN 'weekly' THEN (SELECT weekly_candidates.next
						FROM (SELECT s.step1 + (((((wd.day_num - EXTRACT(dow FROM s.step1)::integer + 7) % 7)::text) || ' days')::interval) AS next
							FROM (SELECT ((SELECT chores_log.tracked_time
									FROM chores_log
									WHERE chores_log.chore_id = h.id AND chores_log.undone = 0
									ORDER BY chores_log.tracked_time DESC
									LIMIT 1)) + ((((1 + (h.period_interval - 1) * 7)::text) || ' days')::interval) AS step1) s,
								(VALUES ('sunday', 0), ('monday', 1), ('tuesday', 2), ('wednesday', 3), ('thursday', 4), ('friday', 5), ('saturday', 6)) wd(day_name, day_num)
							WHERE POSITION((wd.day_name) IN (h.period_config)) > 0) weekly_candidates
						ORDER BY weekly_candidates.next
						LIMIT 1)
					WHEN 'monthly' THEN date_trunc('month', max(l.tracked_time)) + ((h.period_interval::text || ' month')::interval) + ((((h.period_days - 1)::text) || ' day')::interval)
					WHEN 'yearly' THEN victual_local_to_instant((to_char(h.start_date + ((((EXTRACT(year FROM max(l.tracked_time) + ((h.period_interval::text || ' years')::interval))::integer - EXTRACT(year FROM h.start_date)::integer)::text) || ' years')::interval), 'YYYY-MM-DD') || to_char(max(l.tracked_time) + ((h.period_interval::text || ' years')::interval), ' HH24:MI:SS'))::timestamp without time zone, current_setting('TimeZone'), false)
					WHEN 'adaptive' THEN max(l.tracked_time) + ((COALESCE((SELECT chores_execution_average_frequency.average_frequency_hours
						FROM chores_execution_average_frequency
						WHERE chores_execution_average_frequency.chore_id = h.id), 0::double precision)::text || ' hour')::interval)
					ELSE NULL::timestamptz
				END
			END
		END AS next_estimated_execution_time,
		h.track_date_only,
		h.rollover,
		h.next_execution_assigned_to_user_id,
		h.rescheduled_date,
		h.rescheduled_next_execution_assigned_to_user_id
	FROM chores h
		LEFT JOIN chores_log l ON h.id = l.chore_id AND l.undone = 0
	WHERE h.active = 1
	GROUP BY h.id, h.name, h.period_days) x;
