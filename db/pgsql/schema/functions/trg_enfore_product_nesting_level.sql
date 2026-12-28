-- Before the cut-over at 0322: baseline, 0277.
CREATE OR REPLACE FUNCTION trg_enfore_product_nesting_level() RETURNS TRIGGER AS $$
BEGIN
	-- Currently only 1 level is supported: a product may not both have a parent and be one.
	IF NEW.parent_product_id IS NOT NULL THEN
		-- NEW would arrive as a grandchild: the product it names as its parent is itself
		-- already nested under something else.
		IF EXISTS(
			SELECT 1
			FROM products
			WHERE id = NEW.parent_product_id
				AND parent_product_id IS NOT NULL
		) THEN
			RAISE EXCEPTION 'Unsupported product nesting level detected (currently only 1 level is supported)';
		END IF;

		-- NEW would become a middle node: something already treats NEW itself as its parent.
		IF EXISTS(
			SELECT 1
			FROM products p
			WHERE p.parent_product_id = NEW.id
		) THEN
			RAISE EXCEPTION 'Unsupported product nesting level detected (currently only 1 level is supported)';
		END IF;
	END IF;

	RETURN NEW;
END;
$$ LANGUAGE plpgsql;
