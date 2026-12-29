-- Before the cut-over at 0322: baseline, 0275, 0315.
--
-- migrations/0275.pgsql.sql's two functions plus legacy_zero_price.
CREATE OR REPLACE FUNCTION trg_stock_next_use_INS() RETURNS TRIGGER AS $$
BEGIN
	IF victual_tracing() THEN
		PERFORM victual_trace(TG_NAME, 'enter', jsonb_build_object('op', TG_OP, 'table', TG_TABLE_NAME, 'id', NEW.id));
	END IF;

	INSERT INTO stock
		(product_id, amount, best_before_date, purchased_date, stock_id,
		price, open, opened_date, location_id, shopping_location_id, note,
		opened_amount, opened_qu_id, opened_tare, opened_measured_at, legacy_zero_price)
	VALUES
		(NEW.product_id, NEW.amount, NEW.best_before_date, NEW.purchased_date, NEW.stock_id,
		NEW.price, NEW.open, NEW.opened_date, NEW.location_id, NEW.shopping_location_id, NEW.note,
		NEW.opened_amount, NEW.opened_qu_id, NEW.opened_tare, NEW.opened_measured_at, COALESCE(NEW.legacy_zero_price, 0));

	RETURN NEW;
END;
$$ LANGUAGE plpgsql;
