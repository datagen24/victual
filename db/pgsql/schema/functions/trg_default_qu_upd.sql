-- Before the cut-over at 0322: baseline.
CREATE OR REPLACE FUNCTION trg_default_qu_UPD() RETURNS TRIGGER AS $$
BEGIN
	IF COALESCE(NEW.qu_id, 0) = 0 THEN
		NEW.qu_id := (SELECT qu_id_stock FROM products WHERE id = NEW.product_id);
	END IF;

	RETURN NEW;
END;
$$ LANGUAGE plpgsql;
