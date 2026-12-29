-- Battery detail facts and scaling (issue #1164).
BEGIN;

\ir lib/scaling.sql

SELECT plan(6);

SET LOCAL TIME ZONE 'America/New_York';

INSERT INTO batteries (id, name, active, charge_interval_days) VALUES
	(19000, 'Detail scheduled battery', 1, 1),
	(19001, 'Detail unused battery', 1, 5),
	(19002, 'Detail unscheduled battery', 1, 0),
	(19003, 'Detail inactive battery', 0, 0);

INSERT INTO battery_charge_cycles (battery_id, tracked_time, undone) VALUES
	(19000, '2026-03-07 20:30:00.123456-05', 0),
	(19000, '2026-03-06 20:30:00-05', 0),
	(19000, NULL, 0),
	(19000, '2026-03-09 20:30:00-04', 1),
	(19003, '2026-03-07 21:00:00+00', 0);

SELECT results_eq(
	$$SELECT id, last_charged, charge_cycles_count, next_estimated_charge_time
	  FROM batteries_details WHERE id BETWEEN 19000 AND 19003 ORDER BY id$$,
	$$VALUES
		(19000, TIMESTAMPTZ '2026-03-08 01:30:00.123456+00', 3::BIGINT, TIMESTAMPTZ '2026-03-09 00:30:00.123456+00'),
		(19001, NULL, 0::BIGINT, NULL),
		(19002, NULL, 0::BIGINT, TIMESTAMPTZ '2999-12-31 23:59:59+00'),
		(19003, TIMESTAMPTZ '2026-03-07 21:00:00+00', 1::BIGINT, NULL)$$,
	'History counts booked rows with NULL timestamps and excludes undone rows. Only active batteries have schedules.');

SELECT is_empty($$SELECT * FROM batteries_details WHERE id = 19999$$, 'A missing battery has no detail row');

SELECT ok((SELECT 'security_invoker=true' = ANY(reloptions) FROM pg_class WHERE oid = 'batteries_details'::regclass),
	'Battery details uses the privileges of its caller');

INSERT INTO batteries (name, charge_interval_days)
SELECT 'Detail scaling battery ' || b, 30 FROM generate_series(1, 20) b;

INSERT INTO battery_charge_cycles (battery_id, tracked_time)
SELECT b.id, TIMESTAMPTZ '2018-01-01 08:00:00+00' + make_interval(days => cycle * 21)
FROM batteries b CROSS JOIN generate_series(1, 100) cycle
WHERE b.name LIKE 'Detail scaling battery %';

CREATE FUNCTION pg_temp.battery_details_plan() RETURNS JSONB LANGUAGE plpgsql AS $$
DECLARE
	plan JSONB;
BEGIN
	EXECUTE 'EXPLAIN (ANALYZE, FORMAT JSON) SELECT * FROM batteries_details WHERE id = 19000' INTO plan;
	RETURN plan;
END;
$$;

SELECT ok(
	(SELECT SUM((node->>'Actual Rows')::NUMERIC * (node->>'Actual Loops')::NUMERIC) BETWEEN 1 AND 6
	 FROM jsonb_path_query(pg_temp.battery_details_plan(), 'strict $.**') node
	 WHERE node->>'Relation Name' = 'battery_charge_cycles'),
	'The detail predicate reaches the history scans before either aggregate');

SELECT pg_temp.scales_linearly('batteries_details', 'SELECT * FROM batteries_details WHERE id = 19000',
	grow => 'SELECT pg_temp.double_rows(''battery_charge_cycles'')', size_query => 'SELECT COUNT(*) FROM battery_charge_cycles');
SELECT pg_temp.scales_linearly('batteries_details', 'SELECT * FROM batteries_details',
	grow => 'SELECT pg_temp.double_rows(''battery_charge_cycles'')', size_query => 'SELECT COUNT(*) FROM battery_charge_cycles');
SELECT * FROM pg_temp.scaling_results();

SELECT * FROM finish();
ROLLBACK;
