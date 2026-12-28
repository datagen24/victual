-- Before the cut-over at 0322: baseline.
--
-- ---------------------------------------------------------------------------------------
-- prevent_empty_userfields_INS / prevent_empty_userfields_UPD
-- ---------------------------------------------------------------------------------------
-- CREATE TRIGGER prevent_empty_userfields_INS AFTER INSERT ON userfield_values
-- BEGIN
-- 	DELETE FROM userfield_values
-- 	WHERE id = NEW.id
-- 		AND IFNULL(value, '') = '';
-- END;
--
-- CREATE TRIGGER prevent_empty_userfields_UPD AFTER UPDATE ON userfield_values
-- BEGIN
-- 	DELETE FROM userfield_values
-- 	WHERE id = NEW.id
-- 		AND IFNULL(value, '') = '';
-- END;
--
-- Left as genuine AFTER triggers (not converted to BEFORE): they DELETE the row rather
-- than fix up a column on it, so the "own-row fixup" idiom from the README doesn't apply.
-- value is TEXT NOT NULL, so it can legitimately hold '' (unlike the TIMESTAMP/INTEGER
-- columns elsewhere in this batch), and IFNULL(value, '') = '' is ported as
-- COALESCE(value, '') = '' unchanged.
--
-- FIRING ORDER for reviewer: on userfield_values, this trigger and
-- userfield_values_special_handling_INS both fire AFTER INSERT. PostgreSQL fires same-table
-- same-event triggers in name order, and "prevent_empty_userfields_INS" already sorts before
-- "userfield_values_special_handling_INS" (p < u), so no renaming was needed. That order is
-- required for correctness, not just style: for an empty-value 'stock' userfield, this
-- trigger must delete the row before userfield_values_special_handling_INS runs, otherwise
-- the special-handling trigger would copy the (still present) empty value across to a new
-- row keyed by stock_id and this trigger, running second, would then look for NEW.id (the
-- original, already-deleted row) and find nothing left to clean up - leaving a stale empty
-- userfield_values row behind.
CREATE OR REPLACE FUNCTION trg_prevent_empty_userfields_ins() RETURNS TRIGGER AS $$
BEGIN
	DELETE FROM userfield_values
	WHERE id = NEW.id
		AND COALESCE(value, '') = '';

	RETURN NULL;
END;
$$ LANGUAGE plpgsql;
