-- Before the cut-over at 0322: baseline, 0301.
CREATE OR REPLACE FUNCTION trg_default_start_date_when_empty_upd() RETURNS trigger LANGUAGE plpgsql AS $fn$
BEGIN
	IF NEW.start_date IS NULL THEN
		NEW.start_date := date_trunc('second', CURRENT_TIMESTAMP);
	END IF;

	RETURN NEW;
END;
$fn$;
