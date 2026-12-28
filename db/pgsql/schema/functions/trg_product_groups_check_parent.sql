-- Before the cut-over at 0322: 0278.
CREATE OR REPLACE FUNCTION trg_product_groups_check_parent() RETURNS TRIGGER AS $$
DECLARE
	parent_level INTEGER;
	subtree_height INTEGER;
BEGIN
	PERFORM pg_advisory_xact_lock(278, 1);

	IF NEW.parent_product_group_id IS NULL THEN
		RETURN NEW;
	END IF;

	IF NEW.parent_product_group_id = NEW.id THEN
		RAISE EXCEPTION 'Recursive nested product group detected';
	END IF;

	IF EXISTS (
		SELECT 1
		FROM product_groups_resolved pgr
		WHERE pgr.ancestor_product_group_id = NEW.id
			AND pgr.descendant_product_group_id = NEW.parent_product_group_id
	) THEN
		RAISE EXCEPTION 'Recursive nested product group detected';
	END IF;

	SELECT COALESCE(MAX(pgr.depth), 0) INTO parent_level
	FROM product_groups_resolved pgr
	WHERE pgr.descendant_product_group_id = NEW.parent_product_group_id;

	SELECT COALESCE(MAX(pgr.depth), 0) INTO subtree_height
	FROM product_groups_resolved pgr
	WHERE pgr.ancestor_product_group_id = NEW.id;

	IF parent_level + 1 + subtree_height > hierarchy_depth_limit() - 1 THEN
		RAISE EXCEPTION 'Product group nesting depth limit exceeded';
	END IF;

	RETURN NEW;
END;
$$ LANGUAGE plpgsql;
