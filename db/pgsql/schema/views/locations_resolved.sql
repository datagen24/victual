-- Before the cut-over at 0322: 0273, 0301.
-- @depends: hierarchy_depth_limit
--
-- One row per (ancestor, descendant) pair, including every location paired with itself at
-- depth 0, which is the shape recipes_nestings_resolved uses and what lets a caller join
-- "everything at or below X" without a UNION.
--
-- `path` is the *descendant's* display path from its own root, not from the ancestor: it is
-- the same string on every row for a given descendant, and it is what the pickers and the
-- locations list render. The self row is therefore also the cheapest way to ask for one
-- location's path. A location's level — its distance from its root — is MAX(depth) grouped by
-- descendant_location_id, so no separate column is added.
--
-- The separator is " / " and the string is built the way quantity_unit_conversions_resolved
-- builds its path, by concatenation down the recursion.
CREATE OR REPLACE VIEW locations_resolved AS

WITH RECURSIVE tree(id, level, path, id_path) AS (

	-- Roots: no parent, or a parent id nothing answers to.
	SELECT
		l.id,
		0 AS level,
		l.name AS path,
		'/' || l.id::text || '/' AS id_path
	FROM locations l
	WHERE l.parent_location_id IS NULL
		OR NOT EXISTS (SELECT 1 FROM locations p WHERE p.id = l.parent_location_id)

	UNION ALL

	SELECT
		c.id,
		t.level + 1,
		t.path || ' / ' || c.name,
		t.id_path || c.id::text || '/'
	FROM tree t
	JOIN locations c
		ON c.parent_location_id = t.id
	WHERE t.level + 1 < hierarchy_depth_limit()
		AND t.id_path NOT LIKE ('%/' || c.id::text || '/%')
),

-- The ancestor side, walked back up from each node. Bounded by the same two stops, and by
-- the fact that `tree` above already refused to descend past them.
pairs(ancestor_location_id, descendant_location_id, depth) AS (

	SELECT
		t.id AS ancestor_location_id,
		t.id AS descendant_location_id,
		0 AS depth
	FROM tree t

	UNION ALL

	SELECT
		l.parent_location_id,
		p.descendant_location_id,
		p.depth + 1
	FROM pairs p
	JOIN locations l
		ON l.id = p.ancestor_location_id
	JOIN locations a
		ON a.id = l.parent_location_id
	WHERE p.depth + 1 < hierarchy_depth_limit()
)

SELECT
	p.ancestor_location_id,
	p.descendant_location_id,
	p.depth,
	t.path,
	1 AS id -- Dummy, LessQL needs an id column
FROM pairs p
JOIN tree t
	ON t.id = p.descendant_location_id;
