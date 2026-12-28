-- Before the cut-over at 0322: baseline.
CREATE OR REPLACE FUNCTION trg_products_UPD() RETURNS TRIGGER AS $$
BEGIN
	-- Update quantity_unit_conversions_resolved cache
	DELETE FROM cache__quantity_unit_conversions_resolved
	WHERE product_id = NEW.id;

	INSERT INTO cache__quantity_unit_conversions_resolved
		(product_id, from_qu_id, from_qu_name, from_qu_name_plural, to_qu_id, to_qu_name, to_qu_name_plural, factor, path)
	SELECT product_id, from_qu_id, from_qu_name, from_qu_name_plural, to_qu_id, to_qu_name, to_qu_name_plural, factor::text, path
	FROM quantity_unit_conversions_resolved
	WHERE product_id = NEW.id;

	RETURN NULL;
END;
$$ LANGUAGE plpgsql;
