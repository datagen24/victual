-- Before the cut-over at 0322: baseline, 0318.
--
-- Baseline definitions (db/pgsql/baseline/06_triggers_a.sql) with the cache rebuild replaced by
-- refresh_quantity_unit_conversion_cache() and, on insert and update, the written factor checked
-- before its inverse is computed.
-- Writes the inverse conversion and rebuilds the affected cache rows, refusing an out-of-range factor
CREATE OR REPLACE FUNCTION trg_quantity_unit_conversions_INS() RETURNS TRIGGER AS $$
BEGIN
	IF current_setting('victual.in_quc_ins', true) = '1' THEN
		RETURN NULL;
	END IF;
	PERFORM set_config('victual.in_quc_ins', '1', true);

	IF NOT quantity_unit_conversion_factor_in_range(COALESCE(NEW.factor, 1)) THEN
		PERFORM raise_quantity_unit_conversion_out_of_range('its own factor');
	END IF;

	-- Create the inverse QU conversion (see the baseline's note: plain INSERT is equivalent to the
	-- original "INSERT OR REPLACE", there being no real unique constraint to trigger on)
	INSERT INTO quantity_unit_conversions
		(from_qu_id, to_qu_id, factor, product_id)
	VALUES
		(NEW.to_qu_id, NEW.from_qu_id, 1 / COALESCE(NEW.factor, 1), NEW.product_id);

	PERFORM refresh_quantity_unit_conversion_cache(NEW.from_qu_id, NEW.to_qu_id);

	PERFORM set_config('victual.in_quc_ins', '0', true);
	RETURN NULL;
END;
$$ LANGUAGE plpgsql;
