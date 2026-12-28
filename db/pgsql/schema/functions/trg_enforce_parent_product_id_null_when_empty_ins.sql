-- Before the cut-over at 0322: baseline.
CREATE OR REPLACE FUNCTION trg_enforce_parent_product_id_null_when_empty_INS() RETURNS TRIGGER AS $$
BEGIN
	IF NEW.parent_product_id IS NULL THEN
		NEW.parent_product_id := NULL;
	END IF;

	RETURN NEW;
END;
$$ LANGUAGE plpgsql;
