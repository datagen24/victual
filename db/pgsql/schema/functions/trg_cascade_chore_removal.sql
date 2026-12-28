-- Before the cut-over at 0322: baseline.
--
-- ---------------------------------------------------------------------------------------
-- cascade_chore_removal
-- ---------------------------------------------------------------------------------------
-- CREATE TRIGGER cascade_chore_removal AFTER DELETE ON chores
-- BEGIN
-- 	DELETE FROM chores_log
-- 	WHERE chore_id = OLD.id;
--
-- 	DELETE FROM userfield_values
-- 	WHERE object_id = OLD.id
-- 		AND field_id IN (SELECT id FROM userfields WHERE entity = 'chores');
-- END;
CREATE OR REPLACE FUNCTION trg_cascade_chore_removal() RETURNS TRIGGER AS $$
BEGIN
	DELETE FROM chores_log
	WHERE chore_id = OLD.id;

	DELETE FROM userfield_values
	WHERE object_id = OLD.id::text
		AND field_id IN (SELECT id FROM userfields WHERE entity = 'chores');

	RETURN NULL;
END;
$$ LANGUAGE plpgsql;
