-- Before the cut-over at 0322: baseline.
CREATE OR REPLACE FUNCTION trg_stock_next_use_DEL() RETURNS TRIGGER AS $$
BEGIN
	IF victual_tracing() THEN
		PERFORM victual_trace(TG_NAME, 'enter', jsonb_build_object('op', TG_OP, 'table', TG_TABLE_NAME, 'id', OLD.id));
	END IF;

	DELETE FROM stock
	WHERE id = OLD.id;

	RETURN OLD;
END;
$$ LANGUAGE plpgsql;
