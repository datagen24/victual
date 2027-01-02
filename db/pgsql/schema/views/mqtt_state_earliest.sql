-- @depends: chores_current, batteries_current, tasks_current, victual_local_to_instant
CREATE OR REPLACE VIEW mqtt_state_earliest AS
-- Materialize the publisher's original sources before filtering or looking up names.
-- The stable date sort kept each source's encounter order when two instants were equal.
WITH current_chores AS MATERIALIZED (SELECT * FROM public.chores_current),
current_batteries AS MATERIALIZED (SELECT * FROM public.batteries_current),
current_tasks AS MATERIALIZED (SELECT * FROM public.tasks_current),
facts(topic, entity_id, entity_name, due_at, source_position) AS (
	SELECT 'next_chore', c.chore_id, c.chore_name, c.next_estimated_execution_time, c.source_position
	FROM (SELECT c.*, row_number() OVER () AS source_position FROM current_chores c) c
	WHERE c.next_estimated_execution_time < TIMESTAMPTZ '2888-01-01 00:00:00+00'
	UNION ALL
	SELECT 'next_battery', b.battery_id, battery.name, b.next_estimated_charge_time, b.source_position
	FROM (SELECT b.*, row_number() OVER () AS source_position FROM current_batteries b) b
	JOIN public.batteries battery ON battery.id = b.battery_id
	WHERE b.next_estimated_charge_time < TIMESTAMPTZ '2888-01-01 00:00:00+00'
	UNION ALL
	SELECT 'next_task', t.id, t.name,
		public.victual_local_to_instant(t.due_date + TIME '23:59:59', current_setting('TimeZone'), false),
		t.source_position
	FROM (SELECT t.*, row_number() OVER () AS source_position FROM current_tasks t) t
	WHERE t.due_date < DATE '2888-01-01'
)
SELECT topic, entity_id, entity_name, due_at,
	row_number() OVER (PARTITION BY topic ORDER BY due_at, source_position) AS position
FROM facts;

GRANT SELECT ON mqtt_state_earliest TO {{role:mqtt_publisher}};
