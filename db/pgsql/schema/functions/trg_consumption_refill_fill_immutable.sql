-- Before the cut-over at 0322: 0307.
--
-- A fill is history. Only a void changes it, once: the entered facts stay as they were entered, and
-- a voided fill is never revived (ADR-0042 section 5: correct by voiding and recording again).
CREATE OR REPLACE FUNCTION trg_consumption_refill_fill_immutable() RETURNS TRIGGER AS $$
BEGIN
	IF NEW.recipe_id IS DISTINCT FROM OLD.recipe_id
		OR NEW.filled_on IS DISTINCT FROM OLD.filled_on
		OR NEW.supplied_days IS DISTINCT FROM OLD.supplied_days
		OR NEW.note IS DISTINCT FROM OLD.note
		OR NEW.created_at IS DISTINCT FROM OLD.created_at THEN
		RAISE EXCEPTION 'A refill fill is history and cannot be edited; void it and record a new one'
			USING ERRCODE = '23514';
	END IF;

	IF OLD.voided_at IS NOT NULL AND (NEW.voided_at IS DISTINCT FROM OLD.voided_at OR NEW.void_reason IS DISTINCT FROM OLD.void_reason) THEN
		RAISE EXCEPTION 'A voided refill fill cannot be changed or revived'
			USING ERRCODE = '23514';
	END IF;

	RETURN NEW;
END;
$$ LANGUAGE plpgsql;
