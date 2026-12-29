-- Issue #1164. History and schedule facts for the chore details route.
BEGIN;

\ir lib/scaling.sql

SET LOCAL TIME ZONE 'UTC';
SELECT plan(9);

SELECT ok((SELECT reloptions @> ARRAY['security_invoker=true'] FROM pg_class WHERE oid = 'chores_details'::REGCLASS),
	'The details view uses its caller''s privileges');

INSERT INTO users (id, username, password)
VALUES (95800, 'chore-details-assignee', 'fixture'), (95801, 'chore-details-performer', 'fixture');
INSERT INTO chores (id, name, period_type, active, track_date_only, rescheduled_date, next_execution_assigned_to_user_id)
VALUES (95800, 'Chore details scheduled', 'daily', 1, 1, '2026-11-06 04:15:00+00', 95800),
	(95801, 'Chore details inactive', 'daily', 0, 0, '2026-11-06 04:15:00+00', NULL),
	(95802, 'Chore details tied actors', 'manually', 1, 0, NULL, NULL),
	(95803, 'Chore details without executions', 'manually', 1, 0, NULL, NULL);

INSERT INTO chores_log (chore_id, tracked_time, done_by_user_id, skipped, undone)
VALUES (95800, '2026-11-03 01:00:00+00', 95800, 0, 0),
	(95800, '2026-11-03 09:00:00+00', 95801, 0, 0),
	(95800, '2026-11-04 10:00:00+00', 95800, 1, 0),
	(95800, '2026-11-05 00:00:00+00', 95800, 0, 1),
	(95801, '2026-11-03 01:00:00+00', 95801, 0, 0),
	(95802, '2026-11-03 09:00:00+00', 95800, 1, 0),
	(95802, '2026-11-03 09:00:00+00', 95801, 0, 0),
	(95802, '2026-11-03 09:00:00+00', 1, 0, 1);

SELECT results_eq(
	$$SELECT tracked_count, last_tracked, last_done_by_user_id FROM chores_details WHERE id = 95800$$,
	$$VALUES (2::BIGINT, '2026-11-03 09:00:00+00'::TIMESTAMPTZ, 95801)$$,
	'History counts live non-skips and resolves its latest actor'
);
SELECT results_eq(
	$$SELECT next_estimated_execution_time, average_execution_frequency_hours FROM chores_details WHERE id = 95800$$,
	$$VALUES ('2026-11-06 23:59:59+00'::TIMESTAMPTZ, 16.5::DOUBLE PRECISION)$$,
	'The schedule uses the due day and the average includes live skips'
);
SELECT results_eq(
	$$SELECT tracked_count, last_done_by_user_id, next_estimated_execution_time FROM chores_details WHERE id = 95801$$,
	$$VALUES (1::BIGINT, 95801, NULL::TIMESTAMPTZ)$$,
	'An inactive chore retains its history without a current schedule'
);
SELECT ok((SELECT last_done_by_user_id IN (95800, 95801) FROM chores_details WHERE id = 95802),
	'Either live execution at the latest tracked timestamp can supply its actor');
SELECT results_eq(
	$$SELECT tracked_count, last_tracked, last_done_by_user_id, next_estimated_execution_time, average_execution_frequency_hours
	FROM chores_details WHERE id = 95803$$,
	$$VALUES (0::BIGINT, NULL::TIMESTAMPTZ, NULL::INTEGER, NULL::TIMESTAMPTZ, NULL::DOUBLE PRECISION)$$,
	'A manual chore without history has zero executions and no other facts'
);
SELECT is_empty($$SELECT * FROM chores_details WHERE id = 95899$$, 'A missing chore has no details');

INSERT INTO chores (id, name, period_type, start_date)
SELECT c, 'Chore details scaling ' || c, 'adaptive', '2024-01-01 08:00:00+00'::TIMESTAMPTZ
FROM generate_series(95810, 95839) c;
INSERT INTO chores_log (chore_id, tracked_time, done_by_user_id, undone, skipped)
SELECT c, TIMESTAMPTZ '2024-01-01 08:00:00+00' + make_interval(days => e * (2 + c % 5)),
	95800, (e % 23 = 0)::INTEGER, (e % 17 = 0)::INTEGER
FROM generate_series(95810, 95839) c
CROSS JOIN generate_series(1, 100) e;
ANALYZE chores_log, chores;

SELECT pg_temp.scales_linearly('chores_details', 'SELECT * FROM chores_details WHERE id = 95810',
	grow => 'SELECT pg_temp.double_rows(''chores_log'')', size_query => 'SELECT COUNT(*) FROM chores_log');
SELECT pg_temp.exceeds_bound('Negative control: pair every same-chore execution',
	'SELECT COUNT(*) FROM chores_log a JOIN chores_log b ON b.chore_id = a.chore_id',
	grow => 'SELECT pg_temp.double_rows(''chores_log'')', size_query => 'SELECT COUNT(*) FROM chores_log');
SELECT * FROM pg_temp.scaling_results();

SELECT * FROM finish();
ROLLBACK;
