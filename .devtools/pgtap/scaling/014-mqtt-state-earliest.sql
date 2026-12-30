BEGIN;
\ir ../lib/scaling.sql
SELECT plan(3);

INSERT INTO chores (id, name, period_type, start_date)
SELECT 96600 + i, 'MQTT schedule chore ' || i, 'daily', '2030-01-01 09:00+00'
FROM generate_series(1, 10) i;
INSERT INTO chores_log (chore_id, tracked_time)
SELECT 96600 + i, TIMESTAMPTZ '2028-01-01 09:00+00' + n * interval '1 day'
FROM generate_series(1, 10) i CROSS JOIN generate_series(1, 64) n;
INSERT INTO batteries (id, name, charge_interval_days)
SELECT 96600 + i, 'MQTT schedule battery ' || i, 7 FROM generate_series(1, 10) i;
INSERT INTO battery_charge_cycles (battery_id, tracked_time)
SELECT 96600 + i, TIMESTAMPTZ '2028-01-01 10:00+00' + n * interval '7 days'
FROM generate_series(1, 10) i CROSS JOIN generate_series(1, 64) n;
INSERT INTO tasks (name, due_date, done)
SELECT 'MQTT schedule task ' || i, DATE '2030-01-01' + i / 4, (i % 2)::smallint
FROM generate_series(1, 400) i;

SELECT ok((SELECT count(*) FROM mqtt_state_earliest) >= 220, 'The schedule includes chores, batteries and open tasks');
CREATE FUNCTION pg_temp.grow_schedule() RETURNS void LANGUAGE plpgsql AS $$
BEGIN
	PERFORM pg_temp.double_rows('chores_log');
	PERFORM pg_temp.double_rows('battery_charge_cycles');
	PERFORM pg_temp.double_rows('tasks');
END;
$$;
SELECT pg_temp.scales_linearly('mqtt_state_earliest',
	'SELECT topic, entity_id, entity_name, due_at FROM mqtt_state_earliest ORDER BY topic, position',
	grow => 'SELECT pg_temp.grow_schedule()',
	size_query => 'SELECT (SELECT count(*) FROM chores_log) + (SELECT count(*) FROM battery_charge_cycles) + (SELECT count(*) FROM tasks)');
SELECT pg_temp.exceeds_bound('Negative control: compare every pair of tasks',
	'SELECT count(*) FROM tasks a CROSS JOIN tasks b',
	grow => 'SELECT pg_temp.grow_schedule()', size_query => 'SELECT count(*) FROM tasks');
SELECT * FROM pg_temp.scaling_results();

SELECT * FROM finish();
ROLLBACK;
