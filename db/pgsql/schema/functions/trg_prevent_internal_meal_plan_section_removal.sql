-- Before the cut-over at 0322: baseline.
--
-- ---------------------------------------------------------------------------------------
-- prevent_internal_meal_plan_section_removal
-- ---------------------------------------------------------------------------------------
-- CREATE TRIGGER prevent_internal_meal_plan_section_removal BEFORE DELETE ON meal_plan_sections
-- BEGIN
-- 	SELECT CASE WHEN((
-- 		SELECT 1
-- 		FROM meal_plan_sections
-- 		WHERE id = OLD.id
-- 			AND id = -1
-- 	) NOTNULL) THEN RAISE(ABORT, 'This is an internally used/required default section and therefore can''t be deleted') END;
-- END;
CREATE OR REPLACE FUNCTION trg_prevent_internal_meal_plan_section_removal() RETURNS TRIGGER AS $$
BEGIN
	IF EXISTS (
		SELECT 1
		FROM meal_plan_sections
		WHERE id = OLD.id
			AND id = -1
	) THEN
		RAISE EXCEPTION 'This is an internally used/required default section and therefore can''t be deleted';
	END IF;

	RETURN OLD;
END;
$$ LANGUAGE plpgsql;
