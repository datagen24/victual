-- Before the cut-over at 0322: baseline.
CREATE OR REPLACE FUNCTION trg_default_qu_id_price() RETURNS TRIGGER AS $$
BEGIN
	IF COALESCE(NEW.qu_id_price, 0) = 0 THEN
		NEW.qu_id_price := NEW.qu_id_purchase;
	END IF;

	RETURN NEW;
END;
$$ LANGUAGE plpgsql;
