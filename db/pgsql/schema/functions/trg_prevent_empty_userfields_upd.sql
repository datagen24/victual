-- Before the cut-over at 0322: baseline.
CREATE OR REPLACE FUNCTION trg_prevent_empty_userfields_upd() RETURNS TRIGGER AS $$
BEGIN
	DELETE FROM userfield_values
	WHERE id = NEW.id
		AND COALESCE(value, '') = '';

	RETURN NULL;
END;
$$ LANGUAGE plpgsql;
