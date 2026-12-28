-- Before the cut-over at 0322: 0307.
--
-- An explicit date is not earlier than the fill it belongs to, and belongs to an unvoided fill.
-- The service refuses with 422 first; this is the backstop for any other writer.
CREATE OR REPLACE FUNCTION trg_consumption_refill_date_not_before_fill() RETURNS TRIGGER AS $$
DECLARE
	fill_date DATE;
	fill_voided TIMESTAMPTZ;
BEGIN
	SELECT filled_on, voided_at INTO fill_date, fill_voided FROM consumption_refill_fills WHERE id = NEW.fill_id;

	IF NEW.reorder_on < fill_date THEN
		RAISE EXCEPTION 'An explicit reorder date cannot be earlier than the fill it was entered for'
			USING ERRCODE = '23514';
	END IF;

	IF NEW.ended_at IS NULL AND fill_voided IS NOT NULL THEN
		RAISE EXCEPTION 'An explicit reorder date cannot be live on a voided fill'
			USING ERRCODE = '23514';
	END IF;

	RETURN NEW;
END;
$$ LANGUAGE plpgsql;
