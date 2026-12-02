-- Scaling bounds for the household views the MQTT state publication reads besides stock
-- (issue #1159): chores_current, batteries_current and tasks_current
-- (services/Mqtt/StateSnapshotAssembler.php), and the two views chores_current reads
-- for an adaptive chore's schedule.
--
-- The ledger generator books stock only, so this file builds its own history inside its
-- transaction: 30 chores executed every few days for about two years, 20 batteries
-- charged every few weeks for about eight years, and 2,000 tasks of which nine in ten are
-- done. Each growth step doubles the one history table the view grows with, as a later
-- stretch of the same history (pg_temp.double_rows()).

BEGIN;

\ir ../lib/scaling.sql

SELECT plan(6);

INSERT INTO chores (name, period_type, period_days, period_interval, track_date_only, rollover, active)
SELECT 'Scaling chore ' || c,
	(ARRAY['adaptive', 'daily', 'weekly'])[1 + c % 3],
	CASE WHEN c % 3 = 2 THEN 1 ELSE NULL END,
	1, c % 2, 0, 1
FROM generate_series(1, 30) c;

INSERT INTO chores_log (chore_id, tracked_time, done_by_user_id, undone, skipped)
SELECT ch.id,
	TIMESTAMPTZ '2024-01-01 08:00:00+00' + make_interval(days => e * (2 + ch.id % 5), hours => (e * 7 + ch.id) % 12),
	1,
	CASE WHEN e % 23 = 0 THEN 1 ELSE 0 END,
	CASE WHEN e % 17 = 0 THEN 1 ELSE 0 END
FROM chores ch
CROSS JOIN generate_series(1, 100) e
WHERE ch.name LIKE 'Scaling chore %';

INSERT INTO batteries (name, charge_interval_days, active)
SELECT 'Scaling battery ' || b, CASE WHEN b % 4 = 0 THEN 0 ELSE 30 END, 1
FROM generate_series(1, 20) b;

INSERT INTO battery_charge_cycles (battery_id, tracked_time, undone)
SELECT b.id,
	TIMESTAMPTZ '2018-01-01 08:00:00+00' + make_interval(days => e * (20 + b.id % 15)),
	CASE WHEN e % 19 = 0 THEN 1 ELSE 0 END
FROM batteries b
CROSS JOIN generate_series(1, 100) e
WHERE b.name LIKE 'Scaling battery %';

INSERT INTO tasks (name, due_date, done, done_timestamp)
SELECT 'Scaling task ' || t,
	DATE '2024-01-01' + t / 3,
	CASE WHEN t % 10 = 0 THEN 0 ELSE 1 END,
	CASE WHEN t % 10 = 0 THEN NULL ELSE TIMESTAMPTZ '2024-01-01 12:00:00+00' + make_interval(days => t / 3) END
FROM generate_series(1, 2000) t;

SELECT ok(
	(SELECT COUNT(*) FROM chores_log) >= 3000
		AND (SELECT COUNT(*) FROM battery_charge_cycles) >= 2000
		AND (SELECT COUNT(*) FROM tasks) >= 2000,
	'The fixture holds 3,000 chore executions, 2,000 battery charge cycles and 2,000 tasks'
);

SELECT pg_temp.scales_linearly('chores_current', 'SELECT * FROM chores_current',
	grow => 'SELECT pg_temp.double_rows(''chores_log'')', size_query => 'SELECT COUNT(*) FROM chores_log');
SELECT pg_temp.scales_linearly('chores_execution_average_frequency', 'SELECT * FROM chores_execution_average_frequency',
	grow => 'SELECT pg_temp.double_rows(''chores_log'')', size_query => 'SELECT COUNT(*) FROM chores_log');
SELECT pg_temp.scales_linearly('chores_execution_timeline', 'SELECT * FROM chores_execution_timeline',
	grow => 'SELECT pg_temp.double_rows(''chores_log'')', size_query => 'SELECT COUNT(*) FROM chores_log');
SELECT pg_temp.scales_linearly('batteries_current', 'SELECT * FROM batteries_current',
	grow => 'SELECT pg_temp.double_rows(''battery_charge_cycles'')', size_query => 'SELECT COUNT(*) FROM battery_charge_cycles');
SELECT pg_temp.scales_linearly('tasks_current', 'SELECT * FROM tasks_current',
	grow => 'SELECT pg_temp.double_rows(''tasks'')', size_query => 'SELECT COUNT(*) FROM tasks');

SELECT * FROM pg_temp.scaling_results();

SELECT * FROM finish();

ROLLBACK;
