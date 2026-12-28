-- Before the cut-over at 0322: baseline.
CREATE OR REPLACE FUNCTION trg_set_products_default_location_if_empty_stock_log() RETURNS TRIGGER AS $$
BEGIN
	IF NEW.location_id IS NULL THEN
		NEW.location_id := (SELECT location_id FROM products WHERE id = NEW.product_id);
	END IF;

	RETURN NEW;
END;
$$ LANGUAGE plpgsql;
