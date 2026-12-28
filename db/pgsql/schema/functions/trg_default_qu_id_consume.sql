-- Before the cut-over at 0322: baseline.
CREATE OR REPLACE FUNCTION trg_default_qu_id_consume() RETURNS TRIGGER AS $$
BEGIN
	IF COALESCE(NEW.qu_id_consume, 0) = 0 THEN
		NEW.qu_id_consume := NEW.qu_id_stock;
	END IF;

	RETURN NEW;
END;
$$ LANGUAGE plpgsql;
