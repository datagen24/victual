-- Calendar facts, source pruning and scaling (issue #1164).
BEGIN;

\ir lib/scaling.sql

SELECT plan(11);

INSERT INTO users (id, username, password, first_name) VALUES (19100, 'calendar-assignee', 'fixture', 'Jo');
INSERT INTO products (id, name, location_id, qu_id_purchase, qu_id_stock) VALUES
	(19100, 'Calendar facts parent', 2, 2, 2), (19102, 'Calendar empty parent', 2, 2, 2);
INSERT INTO products (id, name, location_id, qu_id_purchase, qu_id_stock, parent_product_id) VALUES
	(19101, 'Calendar facts child', 2, 2, 2, 19100), (19103, 'Calendar separate child', 2, 2, 2, 19102);
INSERT INTO stock (product_id, location_id, best_before_date, amount, stock_id) VALUES
	(19100, 2, '2030-03-20', 1, 'cal-facts-parent'),
	(19101, 2, '2030-03-15', 1, 'cal-facts-child'),
	(19103, 2, NULL, 1, 'cal-facts-separate');
INSERT INTO tasks (id, name, due_date, done) VALUES
	(19100, 'Calendar facts task', '2030-03-15', 0), (19101, 'Calendar completed task', '2030-03-15', 1);
INSERT INTO chores (id, name, period_type, start_date, track_date_only, next_execution_assigned_to_user_id) VALUES
	(19100, 'Calendar facts chore', 'daily', '2030-03-15 08:30:00+00', 1, 19100);
INSERT INTO batteries (id, name, charge_interval_days) VALUES (19100, 'Calendar facts battery', 0);
INSERT INTO recipes (id, name, type) VALUES (19100, 'Calendar facts recipe', 'normal');
INSERT INTO meal_plan_sections (id, name, time_info) VALUES
	(19100, 'Calendar malformed time', 'bad-time'), (19101, 'Calendar empty time', '0');
INSERT INTO meal_plan (id, day, type, recipe_id, product_id, note, section_id) VALUES
	(19100, '2030-03-15', 'recipe', 19100, NULL, NULL, -1),
	(19101, '2030-03-15', 'note', NULL, NULL, 'Calendar facts note', 19100),
	(19102, '2030-03-15', 'product', NULL, 19100, NULL, 19101);

SET LOCAL TIME ZONE 'UTC';

SELECT results_eq(
	$$SELECT event_type, id, start_date, start_instant, all_day, base_name, assignee_name, section_time, recipe_id
	  FROM calendar_event_facts WHERE id BETWEEN 19100 AND 19103 ORDER BY event_type COLLATE "C", id$$,
	$$VALUES
		('battery', 19100, NULL::DATE, TIMESTAMPTZ '2999-12-31 23:59:59+00', false, 'Calendar facts battery', NULL::TEXT, NULL::TEXT, NULL::INTEGER),
		('chore', 19100, NULL, TIMESTAMPTZ '2030-03-15 23:59:59+00', true, 'Calendar facts chore', 'Jo', NULL, NULL),
		('meal_plan_note', 19101, DATE '2030-03-15', NULL, false, 'Calendar facts note', NULL, 'bad-time', NULL),
		('meal_plan_product', 19102, DATE '2030-03-15', NULL, true, 'Calendar facts parent', NULL, '0', NULL),
		('meal_plan_recipe', 19100, DATE '2030-03-15', NULL, true, 'Calendar facts recipe', NULL, NULL, 19100),
		('stock', 19100, DATE '2030-03-15', NULL, true, 'Calendar facts parent', NULL, NULL, NULL),
		('stock', 19101, DATE '2030-03-15', NULL, true, 'Calendar facts child', NULL, NULL, NULL),
		('stock', 19103, NULL, NULL, true, 'Calendar separate child', NULL, NULL, NULL),
		('task', 19100, DATE '2030-03-15', NULL, true, 'Calendar facts task', NULL, NULL, NULL)$$,
	'Calendar facts retain distinct source identities, stock minima, dates, sentinels and raw wall times');

SELECT col_type_is('calendar_event_facts', 'start_date', 'date', 'All-day dates keep their SQL date type');
SELECT col_type_is('calendar_event_facts', 'start_instant', 'timestamp with time zone', 'Timed events retain their instant type');
SELECT ok((SELECT 'security_invoker=true' = ANY(reloptions) FROM pg_class WHERE oid = 'calendar_event_facts'::regclass),
	'Calendar facts use the privileges of the caller');

INSERT INTO stock (product_id, location_id, amount, stock_id)
SELECT 19100, 2, 1, 'calendar-scale-stock-' || row_number FROM generate_series(1, 2000) row_number;
INSERT INTO tasks (name, due_date, done)
SELECT 'Calendar scaling task ' || row_number, DATE '2030-01-01' + row_number / 3,
	CASE WHEN row_number % 10 = 0 THEN 0 ELSE 1 END
FROM generate_series(1, 2000) row_number;

CREATE FUNCTION pg_temp.calendar_relations(statement TEXT) RETURNS SETOF TEXT LANGUAGE plpgsql AS $$
DECLARE
	plan JSONB;
BEGIN
	EXECUTE 'EXPLAIN (ANALYZE, FORMAT JSON) ' || statement INTO plan;
	RETURN QUERY SELECT DISTINCT node->>'Relation Name'
	FROM jsonb_path_query(plan, 'strict $.**') node
	WHERE node ? 'Relation Name' AND (node->>'Actual Loops')::NUMERIC > 0;
END;
$$;

SELECT set_eq(
	$$SELECT * FROM pg_temp.calendar_relations('SELECT * FROM calendar_event_facts WHERE event_type = ''task''')$$,
	$$VALUES ('tasks'::TEXT)$$,
	'A task-only calendar executes no scans from the other sources');
SELECT set_eq(
	$$SELECT * FROM pg_temp.calendar_relations('SELECT * FROM calendar_event_facts WHERE event_type IN (''meal_plan_recipe'', ''meal_plan_note'', ''meal_plan_product'')')$$,
	$$VALUES ('meal_plan'::TEXT), ('meal_plan_sections'), ('recipes'), ('products')$$,
	'A meal-plan-only calendar executes no stock or household history scans');

-- LessQL quotes the source names directly. Also check a bound array under a generic plan.
SET LOCAL plan_cache_mode = force_generic_plan;
PREPARE calendar_gated(TEXT[]) AS SELECT * FROM calendar_event_facts WHERE event_type = ANY($1);
SELECT set_eq(
	$$SELECT * FROM pg_temp.calendar_relations('EXECUTE calendar_gated(ARRAY[''task''])')$$,
	$$VALUES ('tasks'::TEXT)$$,
	'A parameterized task-only calendar executes only the task scan under a generic plan');
DEALLOCATE calendar_gated;
SET LOCAL plan_cache_mode = auto;

SELECT cmp_ok(
	pg_temp.plan_work($$SELECT * FROM calendar_event_facts WHERE event_type = 'task'$$), '<',
	pg_temp.plan_work($$SELECT * FROM calendar_event_facts WHERE event_type IN ('stock', 'task', 'chore', 'battery', 'meal_plan_recipe', 'meal_plan_note', 'meal_plan_product')$$),
	'The restricted calendar does less plan work than the full calendar');

SELECT pg_temp.scales_linearly('calendar_event_facts',
	$$SELECT * FROM calendar_event_facts WHERE event_type IN ('stock', 'task', 'chore', 'battery', 'meal_plan_recipe', 'meal_plan_note', 'meal_plan_product')$$,
	grow => $$SELECT pg_temp.copy_rows_forward('stock', ARRAY['stock_id'], '-calendar-scale')$$,
	size_query => 'SELECT COUNT(*) FROM stock');
SELECT pg_temp.scales_linearly('calendar_event_facts', $$SELECT * FROM calendar_event_facts WHERE event_type = 'task'$$,
	grow => $$SELECT pg_temp.copy_rows_forward('stock', ARRAY['stock_id'], '-calendar-scale')$$,
	size_query => 'SELECT COUNT(*) FROM stock', max_exponent => 0);
SELECT pg_temp.scales_linearly('calendar_event_facts', $$SELECT * FROM calendar_event_facts WHERE event_type = 'task'$$,
	grow => 'SELECT pg_temp.double_rows(''tasks'')', size_query => 'SELECT COUNT(*) FROM tasks');
SELECT * FROM pg_temp.scaling_results();

SELECT * FROM finish();
ROLLBACK;
