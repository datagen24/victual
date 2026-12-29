-- Before the cut-over at 0322: baseline.
CREATE OR REPLACE FUNCTION trg_prevent_adding_no_own_stock_products_to_stock() RETURNS TRIGGER AS $$
BEGIN
	IF victual_tracing() THEN
		PERFORM victual_trace(TG_NAME, 'enter', jsonb_build_object('op', TG_OP, 'table', TG_TABLE_NAME, 'id', NEW.id));
	END IF;

	IF EXISTS(
		SELECT 1
		FROM products p
		WHERE id = NEW.product_id
			AND no_own_stock = 1
	) THEN
		RAISE EXCEPTION 'no_own_stock = 1 products can''t be added to stock';
	END IF;

	RETURN NULL;
END;
$$ LANGUAGE plpgsql;
