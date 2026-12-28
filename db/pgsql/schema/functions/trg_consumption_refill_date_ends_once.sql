-- Before the cut-over at 0322: 0307.
--
-- An explicit date is entered once: it can be ended, and nothing else about it changes.
CREATE OR REPLACE FUNCTION trg_consumption_refill_date_ends_once() RETURNS TRIGGER AS $$
BEGIN
	IF NEW.recipe_id IS DISTINCT FROM OLD.recipe_id
		OR NEW.fill_id IS DISTINCT FROM OLD.fill_id
		OR NEW.reorder_on IS DISTINCT FROM OLD.reorder_on
		OR NEW.created_at IS DISTINCT FROM OLD.created_at THEN
		RAISE EXCEPTION 'An explicit reorder date cannot be edited; end it and enter a new one'
			USING ERRCODE = '23514';
	END IF;

	IF OLD.ended_at IS NOT NULL AND (NEW.ended_at IS DISTINCT FROM OLD.ended_at OR NEW.ended_reason IS DISTINCT FROM OLD.ended_reason) THEN
		RAISE EXCEPTION 'An ended explicit reorder date cannot be revived or changed'
			USING ERRCODE = '23514';
	END IF;

	RETURN NEW;
END;
$$ LANGUAGE plpgsql;
