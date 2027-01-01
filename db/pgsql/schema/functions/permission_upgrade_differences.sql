-- Before the cut-over at 0322: 0320.
--
-- Every difference between a recorded "before" side and the tree as it is now, per
-- operation. For a permission that existed before, "before" is whether the principal held it.
-- For a new one, it is whether the principal held its gate: walking up from the node itself,
-- the first node that existed before is the gate, unless a node on the way has an entry in
-- gates, which then decides (JSON null: every principal held it). A new node that reaches
-- neither was held by nobody.
-- Principals created after the record (a new role) are not compared.
CREATE OR REPLACE FUNCTION permission_upgrade_differences(snapshot JSONB, gates JSONB DEFAULT '{}'::JSONB)
RETURNS TABLE (principal_kind TEXT, principal_id INTEGER, principal_label TEXT, permission_name TEXT, change TEXT)
LANGUAGE plpgsql STABLE AS $fn$
BEGIN
	IF snapshot IS NULL OR NOT (snapshot ? 'principals' AND snapshot ? 'held' AND snapshot ? 'names') THEN
		RAISE EXCEPTION 'permission_upgrade_differences: no snapshot; pass the value permission_snapshot_record() returned'
			USING ERRCODE = 'VP057';
	END IF;

	RETURN QUERY
	WITH RECURSIVE
	snap_names AS (
		SELECT n.name FROM jsonb_array_elements_text(snapshot->'names') AS n(name)
	),
	snap_principals AS (
		SELECT p.* FROM jsonb_to_recordset(snapshot->'principals') AS p(kind TEXT, id INTEGER, label TEXT, owner_missing BOOLEAN)
	),
	snap_held AS (
		SELECT h.kind, h.id, h.name FROM jsonb_to_recordset(snapshot->'held') AS h(kind TEXT, id INTEGER, name TEXT)
	),
	new_names AS (
		SELECT ph.id, ph.name, ph.parent FROM permission_hierarchy ph
		WHERE ph.name NOT IN (SELECT n.name FROM snap_names n)
	),
	-- From each new node upward, starting at the node itself, until a node that either existed
	-- before or has a gate named for it: that node decides. A leaf under a new bundle with a
	-- named gate (PRODUCTS_READ under a STOCK_VIEW an old source lacks) takes the bundle's gate.
	walk AS (
		SELECT nn.name AS leaf, nn.id AS node_id, 0 AS depth FROM new_names nn
		UNION ALL
		SELECT w.leaf, ph.parent, w.depth + 1
		FROM walk w JOIN permission_hierarchy ph ON ph.id = w.node_id
		WHERE ph.parent IS NOT NULL
		AND ph.name NOT IN (SELECT n.name FROM snap_names n)
		AND NOT COALESCE(gates ? ph.name, FALSE)
		AND w.depth < 64
	),
	deciders AS (
		SELECT DISTINCT ON (w.leaf) w.leaf, ph.name AS decider
		FROM walk w JOIN permission_hierarchy ph ON ph.id = w.node_id
		WHERE ph.name IN (SELECT n.name FROM snap_names n) OR COALESCE(gates ? ph.name, FALSE)
		ORDER BY w.leaf, w.depth
	),
	gate_of AS (
		SELECT nn.name AS leaf,
			CASE WHEN COALESCE(gates ? d.decider, FALSE) THEN gates->>d.decider ELSE d.decider END AS gate,
			COALESCE(gates ? d.decider AND jsonb_typeof(gates->d.decider) = 'null', FALSE) AS everyone
		FROM new_names nn LEFT JOIN deciders d ON d.leaf = nn.name
	),
	before_has AS (
		SELECT h.kind, h.id, h.name FROM snap_held h
		UNION
		-- A service package never inherits new descendants, even when a
		-- stored operation also names a bundle in the user's hierarchy.
		SELECT p.kind, p.id, g.leaf FROM snap_principals p CROSS JOIN gate_of g
		WHERE g.everyone AND p.owner_missing IS NOT TRUE AND p.kind NOT IN ('service_key', 'service_credential')
		UNION
		SELECT h.kind, h.id, g.leaf FROM gate_of g JOIN snap_held h ON h.name = g.gate
		WHERE NOT g.everyone AND h.kind NOT IN ('service_key', 'service_credential')
	),
	after_has AS (
		SELECT s.principal_kind AS kind, s.principal_id AS id, s.permission_name AS name
		FROM permission_principal_sets() s
		JOIN snap_principals p ON p.kind = s.principal_kind AND p.id = s.principal_id
		WHERE s.permission_name IS NOT NULL
	),
	changed AS (
		(SELECT a.kind, a.id, a.name, 'gained' AS change FROM after_has a EXCEPT SELECT b.kind, b.id, b.name, 'gained' FROM before_has b)
		UNION ALL
		(SELECT b.kind, b.id, b.name, 'lost' FROM before_has b EXCEPT SELECT a.kind, a.id, a.name, 'lost' FROM after_has a)
	)
	SELECT c.kind, c.id, p.label, c.name, c.change
	FROM changed c JOIN snap_principals p ON p.kind = c.kind AND p.id = c.id
	ORDER BY c.kind, c.id, c.name, c.change;
END
$fn$;
