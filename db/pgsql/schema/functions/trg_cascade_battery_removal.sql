-- Before the cut-over at 0322: baseline.
--
-- ---------------------------------------------------------------------------------------
-- cascade_battery_removal
-- ---------------------------------------------------------------------------------------
-- CREATE TRIGGER cascade_battery_removal AFTER DELETE ON batteries
-- BEGIN
-- 	DELETE FROM battery_charge_cycles
-- 	WHERE battery_id = OLD.id;
--
-- 	DELETE FROM userfield_values
-- 	WHERE object_id = OLD.id
-- 		AND field_id IN (SELECT id FROM userfields WHERE entity = 'batteries');
-- END;
CREATE OR REPLACE FUNCTION trg_cascade_battery_removal() RETURNS TRIGGER AS $$
BEGIN
	DELETE FROM battery_charge_cycles
	WHERE battery_id = OLD.id;

	-- userfield_values.object_id is TEXT; OLD.id is the (integer) battery id, so it needs
	-- an explicit cast - PostgreSQL has no implicit text/integer comparison.
	DELETE FROM userfield_values
	WHERE object_id = OLD.id::text
		AND field_id IN (SELECT id FROM userfields WHERE entity = 'batteries');

	RETURN NULL;
END;
$$ LANGUAGE plpgsql;
