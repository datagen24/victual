-- Before the cut-over at 0322: baseline, 0277.
CREATE OR REPLACE FUNCTION trg_enfore_product_nesting_level() RETURNS TRIGGER AS $$
BEGIN
	IF victual_tracing() THEN
		PERFORM victual_trace(TG_NAME, 'enter', jsonb_build_object('op', TG_OP, 'table', TG_TABLE_NAME, 'id', NEW.id));
	END IF;

	IF NEW.parent_product_id IS NOT NULL THEN
		PERFORM public.assert_product_nesting_level(NEW.id, NEW.parent_product_id);
	END IF;

	RETURN NEW;
END;
$$ LANGUAGE plpgsql;
