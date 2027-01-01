-- Before the cut-over at 0322: baseline, 0318.
--
-- Updates the inverse conversion and rebuilds the affected cache rows, refusing an out-of-range factor
CREATE OR REPLACE FUNCTION trg_quantity_unit_conversions_UPD() RETURNS TRIGGER AS $$
DECLARE
	disjoint boolean;
	inverse_id integer;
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
		AND id <> NEW.id
	RETURNING id INTO inverse_id;

	-- An insert or another move can occupy the destination after the
	-- BEFORE triggers check it. Recheck each moved row after the wait,
	-- before taking any cache locks.
	IF OLD.from_qu_id <> NEW.from_qu_id OR OLD.to_qu_id <> NEW.to_qu_id
		OR OLD.product_id IS DISTINCT FROM NEW.product_id THEN
		PERFORM public.lock_conversion_insert_paths(NEW.from_qu_id, NEW.to_qu_id);
		PERFORM public.assert_conversion_update_unique(NEW.id, NEW.from_qu_id, NEW.to_qu_id, NEW.product_id);
		IF inverse_id IS NOT NULL THEN
			PERFORM public.assert_conversion_update_unique(inverse_id, NEW.to_qu_id, NEW.from_qu_id, NEW.product_id);
		END IF;
	END IF;

	-- A shared endpoint selects both direct directions of the old pair.
	disjoint := OLD.from_qu_id NOT IN (NEW.from_qu_id, NEW.to_qu_id)
		AND OLD.to_qu_id NOT IN (NEW.from_qu_id, NEW.to_qu_id);
	IF disjoint THEN
		-- Wait before either refresh takes its snapshot. A concurrent edit
		-- can replace a cache row while DELETE waits, leaving two copies
		-- when the wider rebuild inserts that product's paths again.
		LOCK TABLE cache__quantity_unit_conversions_resolved IN SHARE ROW EXCLUSIVE MODE;
	END IF;

	PERFORM refresh_quantity_unit_conversion_cache(NEW.from_qu_id, NEW.to_qu_id);
	IF disjoint THEN
		-- A replacement path can avoid both old units. Global paths can also
		-- omit intermediate units. Rebuild both directions for the affected
		-- products while the cache still identifies the old pair.
		PERFORM public.refresh_conversion_paths(OLD.from_qu_id, OLD.to_qu_id, ARRAY(
			SELECT DISTINCT product_id FROM cache__quantity_unit_conversions_resolved
			WHERE from_qu_id IN (OLD.from_qu_id, OLD.to_qu_id, NEW.from_qu_id, NEW.to_qu_id)
				OR to_qu_id IN (OLD.from_qu_id, OLD.to_qu_id, NEW.from_qu_id, NEW.to_qu_id)
		));
	END IF;

	PERFORM set_config('victual.in_quc_upd', '0', true);
	RETURN NULL;
END;
$$ LANGUAGE plpgsql;
