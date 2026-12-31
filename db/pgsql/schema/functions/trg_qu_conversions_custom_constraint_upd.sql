-- Before the cut-over at 0322: baseline.
CREATE OR REPLACE FUNCTION trg_qu_conversions_custom_constraint_UPD() RETURNS TRIGGER AS $$
BEGIN
	IF victual_tracing() THEN
		PERFORM victual_trace(TG_NAME, 'enter', jsonb_build_object('op', TG_OP, 'table', TG_TABLE_NAME, 'id', NEW.id));
	END IF;

	PERFORM public.assert_conversion_update_unique(NEW.id, NEW.from_qu_id, NEW.to_qu_id, NEW.product_id);
	RETURN NEW;
END;
$$ LANGUAGE plpgsql;
