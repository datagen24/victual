-- Before the cut-over at 0322: baseline.
CREATE OR REPLACE FUNCTION trg_qu_conversions_custom_constraint_INS() RETURNS TRIGGER AS $$
BEGIN
	IF victual_tracing() THEN
		PERFORM victual_trace(TG_NAME, 'enter', jsonb_build_object('op', TG_OP, 'table', TG_TABLE_NAME, 'id', NEW.id));
	END IF;

	-- A rejected direct factor never joins a chain. The generated inverse
	-- already holds the forward insert's locks.
	IF current_setting('victual.in_quc_ins', true) IS DISTINCT FROM '1'
		AND NEW.from_qu_id IS NOT NULL AND NEW.to_qu_id IS NOT NULL
		AND public.quantity_unit_conversion_factor_in_range(NEW.factor) THEN
		PERFORM public.lock_conversion_insert_paths(NEW.from_qu_id, NEW.to_qu_id);
	END IF;
	PERFORM public.assert_conversion_insert_unique(NEW.from_qu_id, NEW.to_qu_id, NEW.product_id);
	RETURN NEW;
END;
$$ LANGUAGE plpgsql;
