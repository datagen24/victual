-- Before the cut-over at 0322: baseline.
CREATE OR REPLACE FUNCTION trg_products_DELETE() RETURNS TRIGGER AS $$
BEGIN
	-- Update quantity_unit_conversions_resolved cache
	DELETE FROM cache__quantity_unit_conversions_resolved
	WHERE product_id = OLD.id;

	RETURN NULL;
END;
$$ LANGUAGE plpgsql;
