-- Before the cut-over at 0322: baseline.
CREATE OR REPLACE FUNCTION trg_shopping_list_defaults_INS() RETURNS TRIGGER AS $$
BEGIN
	IF NEW.qu_id IS NULL THEN
		NEW.qu_id := (SELECT qu_id_purchase FROM products WHERE id = NEW.product_id);
	END IF;

	RETURN NEW;
END;
$$ LANGUAGE plpgsql;
