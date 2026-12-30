-- Current task associations and scaling (issue #1164).
BEGIN;

\ir lib/scaling.sql

SELECT plan(6);

INSERT INTO users (id, username, password, first_name, last_name, row_created_timestamp) VALUES
	(19000, 'tasks-assignee', 'fixture', 'Jo', 'López', '2026-03-07 20:30:00.123456-05'),
	(0, 'tasks-zero-assignee', 'fixture', NULL, NULL, NULL);

INSERT INTO task_categories (id, name, active, row_created_timestamp) VALUES
	(19000, 'Tasks active category', 1, '2026-03-08 20:30:00.654321-04'),
	(19001, 'Tasks inactive category', 0, NULL),
	(0, 'Tasks zero category', 1, NULL);

INSERT INTO tasks (id, name, done, assigned_to_user_id, category_id) VALUES
	(19000, 'Assigned task', 0, 19000, 19000),
	(19001, 'Task with null IDs', 0, NULL, NULL),
	(19002, 'Task with missing IDs', 0, 19999, 19999),
	(19003, 'Task with inactive category', 0, 19000, 19001),
	(19004, 'Task with zero IDs', 0, 0, 0),
	(19005, 'Completed task with associations', 1, 19000, 19000);

SELECT results_eq(
	$$SELECT id, assignee_id, assignee_display_name, category_id, category_name
	  FROM tasks_current_resolved WHERE id BETWEEN 19000 AND 19005 ORDER BY id$$,
	$$VALUES
		(19000, 19000, 'Jo López', 19000, 'Tasks active category'),
		(19001, NULL, NULL, NULL, NULL),
		(19002, NULL, NULL, NULL, NULL),
		(19003, 19000, 'Jo López', NULL, NULL),
		(19004, NULL, NULL, NULL, NULL)$$,
	'Open tasks resolve existing nonzero assignees and active nonzero categories');

SELECT col_type_is('tasks_current_resolved', 'assignee_created_at', 'timestamp with time zone',
	'The assignee timestamp stays an instant for the application wire formatter');
SELECT col_type_is('tasks_current_resolved', 'category_created_at', 'timestamp with time zone',
	'The category timestamp stays an instant for the application wire formatter');

SELECT ok((SELECT 'security_invoker=true' = ANY(reloptions) FROM pg_class WHERE oid = 'tasks_current_resolved'::regclass),
	'Current task associations use the privileges of the caller');

INSERT INTO tasks (name, due_date, done, assigned_to_user_id, category_id)
SELECT 'Task scaling fixture ' || R, DATE '2024-01-01' + R / 3,
	CASE WHEN R % 10 = 0 THEN 0 ELSE 1 END,
	CASE WHEN R % 3 = 0 THEN 19000 ELSE NULL END,
	CASE WHEN R % 4 = 0 THEN 19000 ELSE 19001 END
FROM generate_series(1, 2000) R;

SELECT pg_temp.scales_linearly('tasks_current_resolved', 'SELECT * FROM tasks_current_resolved',
	grow => 'SELECT pg_temp.double_rows(''tasks'')', size_query => 'SELECT COUNT(*) FROM tasks');
SELECT pg_temp.scales_linearly('tasks_current_resolved', 'SELECT * FROM tasks_current_resolved WHERE id = 19000',
	grow => 'SELECT pg_temp.double_rows(''tasks'')', size_query => 'SELECT COUNT(*) FROM tasks');
SELECT * FROM pg_temp.scaling_results();

SELECT * FROM finish();
ROLLBACK;
