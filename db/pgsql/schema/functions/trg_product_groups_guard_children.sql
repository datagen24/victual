-- Before the cut-over at 0322: 0278.
CREATE OR REPLACE FUNCTION trg_product_groups_guard_children() RETURNS TRIGGER AS $$
BEGIN
	PERFORM pg_advisory_xact_lock(278, 1);

	IF EXISTS (SELECT 1 FROM product_groups WHERE parent_product_group_id = OLD.id) THEN
		RAISE EXCEPTION 'Product group has child groups';
	END IF;

	RETURN OLD;
END;
$$ LANGUAGE plpgsql;
