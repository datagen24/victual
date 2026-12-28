-- Before the cut-over at 0322: baseline.
CREATE OR REPLACE FUNCTION trg_stock_next_use_DEL() RETURNS TRIGGER AS $$
BEGIN
	DELETE FROM stock
	WHERE id = OLD.id;

	RETURN OLD;
END;
$$ LANGUAGE plpgsql;
