-- @depends: tasks_current, users_dto
CREATE OR REPLACE VIEW tasks_current_resolved WITH (security_invoker = true) AS
SELECT t.id,
	u.id AS assignee_id,
	u.username AS assignee_username,
	u.first_name AS assignee_first_name,
	u.last_name AS assignee_last_name,
	u.row_created_timestamp AS assignee_created_at,
	u.display_name AS assignee_display_name,
	u.picture_file_name AS assignee_picture_file_name,
	c.id AS category_id,
	c.name AS category_name,
	c.description AS category_description,
	c.row_created_timestamp AS category_created_at,
	c.active AS category_active
FROM tasks_current t
	LEFT JOIN users_dto u ON u.id = NULLIF(t.assigned_to_user_id, 0)
	LEFT JOIN task_categories c ON c.id = NULLIF(t.category_id, 0) AND c.active = 1;
