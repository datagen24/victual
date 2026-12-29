-- @depends: stock_current, tasks_current, chores_current, batteries_current, users_dto
CREATE OR REPLACE VIEW calendar_event_facts WITH (security_invoker = true) AS
WITH meal_plan_section_facts AS NOT MATERIALIZED (
	SELECT m.id, m.day, m.type, m.recipe_id, m.note, m.product_id,
		s.name AS section_name, s.time_info AS section_time,
		COALESCE(s.time_info IN ('', '0'), true) AS all_day
	FROM meal_plan m
		LEFT JOIN meal_plan_sections s ON s.id = m.section_id
)
-- Fixed source names let the caller's event_type filter prune unrelated branches.
SELECT 'stock'::text AS event_type, p.id, s.best_before_date AS start_date,
	NULL::timestamptz AS start_instant, true AS all_day, p.name AS base_name,
	NULL::integer AS assignee_id, NULL::text AS assignee_name,
	NULL::text AS section_name, NULL::text AS section_time, NULL::integer AS recipe_id
FROM stock_current s
	JOIN products p ON p.id = s.product_id
WHERE s.amount > 0

UNION ALL

SELECT 'task', t.id, t.due_date, NULL, true, t.name, NULL, NULL, NULL, NULL, NULL
FROM tasks_current t

UNION ALL

SELECT 'chore', c.chore_id, NULL, c.next_estimated_execution_time,
	COALESCE(c.track_date_only = 1, false), c.chore_name,
	c.next_execution_assigned_to_user_id, u.display_name, NULL, NULL, NULL
FROM chores_current c
	LEFT JOIN users_dto u ON u.id = NULLIF(c.next_execution_assigned_to_user_id, 0)

UNION ALL

SELECT 'battery', b.id, NULL, c.next_estimated_charge_time, false, b.name, NULL, NULL, NULL, NULL, NULL
FROM batteries_current c
	JOIN batteries b ON b.id = c.battery_id

UNION ALL

SELECT 'meal_plan_recipe', m.id, m.day, NULL, m.all_day, r.name,
	NULL, NULL, m.section_name, m.section_time, m.recipe_id
FROM meal_plan_section_facts m
	LEFT JOIN recipes r ON r.id = m.recipe_id AND r.type = 'normal'
WHERE m.type = 'recipe'

UNION ALL

SELECT 'meal_plan_note', m.id, m.day, NULL, m.all_day, m.note,
	NULL, NULL, m.section_name, m.section_time, NULL
FROM meal_plan_section_facts m
WHERE m.type = 'note'

UNION ALL

SELECT 'meal_plan_product', m.id, m.day, NULL, m.all_day, p.name,
	NULL, NULL, m.section_name, m.section_time, NULL
FROM meal_plan_section_facts m
	LEFT JOIN products p ON p.id = m.product_id
WHERE m.type = 'product';
