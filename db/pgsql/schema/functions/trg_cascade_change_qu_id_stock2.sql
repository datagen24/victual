-- Before the cut-over at 0322: baseline, 0275.
--
-- The rescale trigger loses only its tare line; quick_consume_amount, quick_open_amount and
-- calories are untouched and unrelated to this plan.
CREATE OR REPLACE FUNCTION trg_cascade_change_qu_id_stock2() RETURNS TRIGGER AS $$
DECLARE
	v_factor DOUBLE PRECISION;
BEGIN
	v_factor := COALESCE((SELECT factor FROM quantity_unit_conversions_resolved WHERE product_id = NEW.id AND from_qu_id = OLD.qu_id_stock AND to_qu_id = NEW.qu_id_stock LIMIT 1), 1.0);

	NEW.quick_consume_amount := NEW.quick_consume_amount * v_factor;
	NEW.quick_open_amount := NEW.quick_open_amount * v_factor;
	NEW.calories := NEW.calories / v_factor;

	RETURN NEW;
END;
$$ LANGUAGE plpgsql;
