-- Before the cut-over at 0322: baseline, 0275, 0315.
--
-- Writes an update through stock_next_use to stock, carrying legacy_zero_price with the price it describes
CREATE OR REPLACE FUNCTION trg_stock_next_use_UPD() RETURNS TRIGGER AS $$
BEGIN
	IF victual_tracing() THEN
		PERFORM victual_trace(TG_NAME, 'enter', jsonb_build_object('op', TG_OP, 'table', TG_TABLE_NAME, 'id', NEW.id));
	END IF;

	UPDATE stock
	SET product_id = NEW.product_id,
		amount = NEW.amount,
		best_before_date = NEW.best_before_date,
		purchased_date = NEW.purchased_date,
		stock_id = NEW.stock_id,
		price = NEW.price,
		open = NEW.open,
		opened_date = NEW.opened_date,
		location_id = NEW.location_id,
		shopping_location_id = NEW.shopping_location_id,
		note = NEW.note,
		opened_amount = NEW.opened_amount,
		opened_qu_id = NEW.opened_qu_id,
		opened_tare = NEW.opened_tare,
		opened_measured_at = NEW.opened_measured_at,
		legacy_zero_price = NEW.legacy_zero_price
	WHERE id = NEW.id;

	RETURN NEW;
END;
$$ LANGUAGE plpgsql;
