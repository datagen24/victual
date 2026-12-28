-- Before the cut-over at 0322: 0307.
--
-- Voiding a fill ends the explicit date entered for it. An older fill's date was already ended by
-- the newer fill, so voiding the newer fill revives nothing.
CREATE OR REPLACE FUNCTION trg_consumption_refill_void_ends_dates() RETURNS TRIGGER AS $$
BEGIN
	UPDATE consumption_refill_dates
	SET ended_at = now(), ended_reason = 'fill_voided'
	WHERE fill_id = NEW.id AND ended_at IS NULL;
	RETURN NULL;
END;
$$ LANGUAGE plpgsql;
