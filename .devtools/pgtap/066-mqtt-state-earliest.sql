-- The publisher reads only dated rows. Position 1 supplies a topic's state.
BEGIN;
SELECT plan(8);
SET LOCAL TIME ZONE 'America/Los_Angeles';
TRUNCATE chores, batteries, tasks CASCADE;

SELECT is_empty('SELECT * FROM mqtt_state_earliest', 'Empty schedules have no facts');

INSERT INTO chores (id, name, period_type, start_date, active) VALUES
	(90660, 'Dated chore', 'daily', '2030-03-10 16:00:00.654321+00', 1),
	(90661, 'Manual chore', 'manually', NULL, 1),
	(90662, 'Inactive chore', 'daily', '2020-01-01 00:00:00+00', 0);
INSERT INTO batteries (id, name, charge_interval_days, active) VALUES
	(90660, 'Dated battery', 1, 1), (90661, 'Undated battery', 0, 1), (90662, 'Inactive battery', 1, 0);
INSERT INTO battery_charge_cycles (battery_id, tracked_time, undone) VALUES
	(90660, '2030-03-09 17:00:00.123456+00', 0), (90660, '2031-03-09 17:00:00+00', 1),
	(90662, '2020-01-01 00:00:00+00', 0);
INSERT INTO tasks (id, name, due_date, done) VALUES
	(90660, 'First task', '2030-03-10', 0), (90661, 'Second task', '2030-03-11', 0),
	(90662, 'Undated task', NULL, 0), (90663, 'Done task', '2020-01-01', 1),
	(90664, 'Sentinel date', '2888-01-01', 0), (90665, 'Last local day', '2887-12-31', 0);

SELECT results_eq(
	$$SELECT topic, entity_id, entity_name, due_at, position FROM mqtt_state_earliest ORDER BY topic, position$$,
	$$VALUES ('next_battery', 90660, 'Dated battery', TIMESTAMPTZ '2030-03-10 16:00:00.123456+00', 1::bigint),
		('next_chore', 90660, 'Dated chore', TIMESTAMPTZ '2030-03-10 16:00:00.654321+00', 1::bigint),
		('next_task', 90660, 'First task', TIMESTAMPTZ '2030-03-11 06:59:59+00', 1::bigint),
		('next_task', 90661, 'Second task', TIMESTAMPTZ '2030-03-12 06:59:59+00', 2::bigint),
		('next_task', 90665, 'Last local day', TIMESTAMPTZ '2888-01-01 07:59:59+00', 3::bigint)$$,
	'Eligible rows keep microseconds, local day ends and per-topic position');
SELECT results_eq(
	$$SELECT attname::text COLLATE "default" FROM pg_attribute WHERE attrelid = 'mqtt_state_earliest'::regclass
		AND attnum > 0 AND NOT attisdropped ORDER BY attnum$$,
	$$VALUES ('topic'), ('entity_id'), ('entity_name'), ('due_at'), ('position')$$,
	'The reader can see only the MQTT schedule facts');

-- The privileges of this reader and the reader itself disappear at rollback.
SELECT 'mqtt_earliest_probe_' || pg_backend_pid() AS reader \gset
CREATE ROLE :"reader" NOLOGIN;
GRANT USAGE ON SCHEMA public TO :"reader";
GRANT SELECT ON mqtt_state_earliest TO :"reader";
GRANT EXECUTE ON FUNCTION victual_local_to_instant(timestamp, text, boolean) TO :"reader";
SELECT ok(NOT has_any_column_privilege(:'reader', 'tasks', 'SELECT')
	AND NOT has_any_column_privilege(:'reader', 'chores_log', 'SELECT')
	AND NOT has_any_column_privilege(:'reader', 'batteries', 'SELECT')
	AND NOT has_any_column_privilege(:'reader', 'stock', 'SELECT'),
	'The fixture reader cannot read the underlying household rows or stock prices');
SET LOCAL ROLE :"reader";
SELECT count(*) AS facts, count(*) FILTER (WHERE position = 1) AS earliest
FROM mqtt_state_earliest \gset restricted_
RESET ROLE;
SELECT is(:'restricted_facts'::bigint, 5::bigint, 'The restricted reader receives all five facts');
SELECT is(:'restricted_earliest'::bigint, 3::bigint, 'The restricted reader can identify one earliest row per topic');

SET LOCAL TIME ZONE 'UTC';
SELECT is((SELECT due_at FROM mqtt_state_earliest WHERE topic = 'next_task' AND position = 1),
	TIMESTAMPTZ '2030-03-10 23:59:59+00', 'A UTC household publishes the end of its own date');
SELECT is((SELECT due_at FROM mqtt_state_earliest WHERE topic = 'next_battery' AND position = 1),
	TIMESTAMPTZ '2030-03-10 17:00:00.123456+00', 'A UTC battery cycle advances by a UTC calendar day');

SELECT * FROM finish();
ROLLBACK;
