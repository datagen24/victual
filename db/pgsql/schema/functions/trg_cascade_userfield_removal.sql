-- Before the cut-over at 0322: baseline.
--
-- ---------------------------------------------------------------------------------------
-- cascade_userfield_removal
-- ---------------------------------------------------------------------------------------
-- CREATE TRIGGER cascade_userfield_removal AFTER DELETE ON userfields
-- BEGIN
-- 	DELETE FROM userfield_values
-- 	WHERE object_id = OLD.id
-- 		AND field_id = OLD.id;
-- END;
--
-- NOTE for reviewer: ported literally, including what looks like a pre-existing upstream
-- quirk - it deletes by "object_id = OLD.id AND field_id = OLD.id" (i.e. it only removes
-- userfield_values rows whose object_id happens to numerically equal the deleted
-- userfield's own id), not "field_id = OLD.id" alone. The porting rule is "a faithful port
-- is the goal; behaviour changes are bugs", so this is preserved exactly, type-casted only
-- where PostgreSQL needs it.
CREATE OR REPLACE FUNCTION trg_cascade_userfield_removal() RETURNS TRIGGER AS $$
BEGIN
	DELETE FROM userfield_values
	WHERE object_id = OLD.id::text
		AND field_id = OLD.id;

	RETURN NULL;
END;
$$ LANGUAGE plpgsql;
