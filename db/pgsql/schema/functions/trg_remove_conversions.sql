-- Before the cut-over at 0322: baseline.
CREATE OR REPLACE FUNCTION trg_remove_conversions() RETURNS TRIGGER AS $$
BEGIN
	DELETE FROM quantity_unit_conversions
	WHERE from_qu_id = OLD.id
		OR to_qu_id = OLD.id;

	RETURN NULL;
END;
$$ LANGUAGE plpgsql;
