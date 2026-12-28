-- Before the cut-over at 0322: 0307.
--
-- A closed order stays closed (ADR-0042 section 5): received and cancelled are final, and the dates
-- and the recipe an order was recorded with do not change.
CREATE OR REPLACE FUNCTION trg_consumption_refill_order_closed_final() RETURNS TRIGGER AS $$
BEGIN
	IF NEW.recipe_id IS DISTINCT FROM OLD.recipe_id
		OR NEW.ordered_on IS DISTINCT FROM OLD.ordered_on
		OR NEW.created_at IS DISTINCT FROM OLD.created_at THEN
		RAISE EXCEPTION 'A refill order cannot be edited; cancel it and record a new one'
			USING ERRCODE = '23514';
	END IF;

	IF OLD.state <> 'open' AND (NEW.state IS DISTINCT FROM OLD.state
		OR NEW.received_fill_id IS DISTINCT FROM OLD.received_fill_id
		OR NEW.closed_at IS DISTINCT FROM OLD.closed_at) THEN
		RAISE EXCEPTION 'A closed refill order cannot be reopened or changed'
			USING ERRCODE = '23514';
	END IF;

	RETURN NEW;
END;
$$ LANGUAGE plpgsql;
