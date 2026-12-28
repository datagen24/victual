-- Before the cut-over at 0322: baseline.
CREATE OR REPLACE FUNCTION trg_prevent_adding_no_own_stock_products_to_stock() RETURNS TRIGGER AS $$
BEGIN
	IF EXISTS(
		SELECT 1
		FROM products p
		WHERE id = NEW.product_id
			AND no_own_stock = 1
	) THEN
		RAISE EXCEPTION 'no_own_stock = 1 products can''t be added to stock';
	END IF;

	RETURN NULL;
END;
$$ LANGUAGE plpgsql;
