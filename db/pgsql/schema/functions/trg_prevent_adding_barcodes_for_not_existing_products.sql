-- Before the cut-over at 0322: baseline.
CREATE OR REPLACE FUNCTION trg_prevent_adding_barcodes_for_not_existing_products() RETURNS TRIGGER AS $$
BEGIN
	IF NOT EXISTS(
		SELECT 1
		FROM products p
		WHERE id = NEW.product_id
	) THEN
		RAISE EXCEPTION 'product_id doesn''t reference a existing product';
	END IF;

	RETURN NULL;
END;
$$ LANGUAGE plpgsql;
