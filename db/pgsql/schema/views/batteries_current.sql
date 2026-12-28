-- Before the cut-over at 0322: baseline, 0301.
CREATE OR REPLACE VIEW batteries_current AS
SELECT b.id,
	b.id AS battery_id,
	max(l.tracked_time) AS last_tracked_time,
	CASE
		WHEN b.charge_interval_days = 0 THEN '2999-12-31 23:59:59+00'::timestamptz
		ELSE max(l.tracked_time) + ((b.charge_interval_days::text || ' day'::text)::interval)
	END AS next_estimated_charge_time
FROM batteries b
	LEFT JOIN battery_charge_cycles l ON b.id = l.battery_id AND l.undone = 0
WHERE b.active = 1
GROUP BY b.id, b.charge_interval_days;
