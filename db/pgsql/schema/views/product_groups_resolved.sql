-- Before the cut-over at 0322: 0278, 0301.
-- @depends: hierarchy_depth_limit
--
-- One row per (ancestor, descendant) pair, including every group paired with itself at depth
-- 0. `path` is the descendant's display path from its own root, the same string on every row
-- for a given descendant; a group's level is MAX(depth) grouped by descendant_product_group_id,
-- so no separate column is added. Built exactly as locations_resolved is, including both stops
-- (the depth cap, and refusing to revisit an id already on the path) that keep the recursion
-- correct against data no trigger ever saw.
CREATE OR REPLACE VIEW product_groups_resolved AS

WITH RECURSIVE tree(id, level, path, id_path) AS (

	SELECT
		pg.id,
		0 AS level,
		pg.name AS path,
		'/' || pg.id::text || '/' AS id_path
	FROM product_groups pg
	WHERE pg.parent_product_group_id IS NULL
		OR NOT EXISTS (SELECT 1 FROM product_groups p WHERE p.id = pg.parent_product_group_id)

	UNION ALL

	SELECT
		c.id,
		t.level + 1,
		t.path || ' / ' || c.name,
		t.id_path || c.id::text || '/'
	FROM tree t
	JOIN product_groups c
		ON c.parent_product_group_id = t.id
	WHERE t.level + 1 < hierarchy_depth_limit()
		AND t.id_path NOT LIKE ('%/' || c.id::text || '/%')
),

pairs(ancestor_product_group_id, descendant_product_group_id, depth) AS (

	SELECT
		t.id AS ancestor_product_group_id,
		t.id AS descendant_product_group_id,
		0 AS depth
	FROM tree t

	UNION ALL

	SELECT
		pg.parent_product_group_id,
		p.descendant_product_group_id,
		p.depth + 1
	FROM pairs p
	JOIN product_groups pg
		ON pg.id = p.ancestor_product_group_id
	JOIN product_groups a
		ON a.id = pg.parent_product_group_id
	WHERE p.depth + 1 < hierarchy_depth_limit()
)

SELECT
	p.ancestor_product_group_id,
	p.descendant_product_group_id,
	p.depth,
	t.path,
	1 AS id -- Dummy, LessQL needs an id column
FROM pairs p
JOIN tree t
	ON t.id = p.descendant_product_group_id;
