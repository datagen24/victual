-- @depends: batteries_current
CREATE OR REPLACE VIEW batteries_details WITH (security_invoker = true) AS
SELECT b.id,
	history.last_charged,
	COALESCE(history.charge_cycles_count, 0) AS charge_cycles_count,
	current_charge.next_estimated_charge_time
FROM batteries b
	LEFT JOIN (
		SELECT battery_id, max(tracked_time) AS last_charged, count(*) AS charge_cycles_count
		FROM battery_charge_cycles
		WHERE undone = 0
		GROUP BY battery_id
	) history ON history.battery_id = b.id
	LEFT JOIN batteries_current current_charge ON current_charge.battery_id = b.id;
