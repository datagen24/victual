-- Before the cut-over at 0322: baseline, 0318.
--
-- Updates the inverse conversion and rebuilds the affected cache rows, refusing an out-of-range factor
CREATE OR REPLACE FUNCTION trg_quantity_unit_conversions_UPD() RETURNS TRIGGER AS $$
BEGIN
	IF victual_tracing() THEN
		PERFORM victual_trace(TG_NAME, 'enter', jsonb_build_object('op', TG_OP, 'table', TG_TABLE_NAME, 'id', NEW.id));
	END IF;

	IF current_setting('victual.in_quc_upd', true) = '1' THEN
		RETURN NULL;
	END IF;
	PERFORM set_config('victual.in_quc_upd', '1', true);

	IF NOT quantity_unit_conversion_factor_in_range(COALESCE(NEW.factor, 1)) THEN
		PERFORM raise_quantity_unit_conversion_out_of_range('its own factor');
	END IF;

	-- A product merge has already moved both directions when its AFTER triggers run.
	UPDATE quantity_unit_conversions
	SET factor = CASE
			-- A product move can start on the generated inverse. Taking its
			-- reciprocal again can change the original factor by one ULP.
			WHEN NEW.product_id IS DISTINCT FROM OLD.product_id AND NEW.factor = OLD.factor THEN factor
			ELSE 1 / COALESCE(NEW.factor, 1)
		END,
		from_qu_id = NEW.to_qu_id,
		to_qu_id = NEW.from_qu_id,
		product_id = NEW.product_id
	WHERE from_qu_id = OLD.to_qu_id
		AND to_qu_id = OLD.from_qu_id
		AND product_id IS NOT DISTINCT FROM OLD.product_id
		AND id <> NEW.id;

	PERFORM refresh_quantity_unit_conversion_cache(NEW.from_qu_id, NEW.to_qu_id);
	-- A shared endpoint selects both cached directions of the old pair in the refresh above.
	-- For disjoint pairs, check paths through the old units after the new pair passes.
	IF OLD.from_qu_id NOT IN (NEW.from_qu_id, NEW.to_qu_id)
		AND OLD.to_qu_id NOT IN (NEW.from_qu_id, NEW.to_qu_id) THEN
		PERFORM refresh_quantity_unit_conversion_cache(OLD.from_qu_id, OLD.to_qu_id);
	END IF;

	PERFORM set_config('victual.in_quc_upd', '0', true);
	RETURN NULL;
END;
$$ LANGUAGE plpgsql;
