-- Before the cut-over at 0322: baseline.
CREATE OR REPLACE FUNCTION trg_qu_conversions_custom_constraint_INS() RETURNS TRIGGER AS $$
BEGIN
	-- Necessary because unique constraints don't include NULL values in SQLite
	IF EXISTS(
		SELECT 1
		FROM quantity_unit_conversions
		WHERE from_qu_id = NEW.from_qu_id
			AND to_qu_id = NEW.to_qu_id
			AND COALESCE(product_id, 0) = COALESCE(NEW.product_id, 0)
	) THEN
		RAISE EXCEPTION 'QU conversion already exists';
	END IF;

	RETURN NEW;
END;
$$ LANGUAGE plpgsql;
