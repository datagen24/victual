-- Before the cut-over at 0322: baseline, 0318.
--
-- Updates the inverse conversion and rebuilds the affected cache rows, refusing an out-of-range factor
CREATE OR REPLACE FUNCTION trg_quantity_unit_conversions_UPD() RETURNS TRIGGER AS $$
BEGIN
	IF current_setting('victual.in_quc_upd', true) = '1' THEN
		RETURN NULL;
	END IF;
	PERFORM set_config('victual.in_quc_upd', '1', true);

	IF NOT quantity_unit_conversion_factor_in_range(COALESCE(NEW.factor, 1)) THEN
		PERFORM raise_quantity_unit_conversion_out_of_range('its own factor');
	END IF;

	-- Update the inverse QU conversion
	UPDATE quantity_unit_conversions
	SET factor = 1 / COALESCE(NEW.factor, 1),
		from_qu_id = NEW.to_qu_id,
		to_qu_id = NEW.from_qu_id
	WHERE from_qu_id = OLD.to_qu_id
		AND to_qu_id = OLD.from_qu_id
		AND COALESCE(product_id, -1) = COALESCE(NEW.product_id, -1);

	PERFORM refresh_quantity_unit_conversion_cache(NEW.from_qu_id, NEW.to_qu_id);

	PERFORM set_config('victual.in_quc_upd', '0', true);
	RETURN NULL;
END;
$$ LANGUAGE plpgsql;
