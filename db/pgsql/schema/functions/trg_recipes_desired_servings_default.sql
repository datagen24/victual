-- Before the cut-over at 0322: baseline.
--
-- ---------------------------------------------------------------------------------------
-- recipes_desired_servings_default
-- ---------------------------------------------------------------------------------------
-- CREATE TRIGGER recipes_desired_servings_default AFTER INSERT ON recipes
-- BEGIN
-- 	UPDATE recipes
-- 	SET desired_servings = base_servings
-- 	WHERE id = NEW.id;
-- END;
--
-- Own-row fixup with no condition at all -> BEFORE INSERT assigning NEW.desired_servings
-- directly, unconditionally overwriting whatever the client supplied, exactly as the
-- original AFTER UPDATE did.
CREATE OR REPLACE FUNCTION trg_recipes_desired_servings_default() RETURNS TRIGGER AS $$
BEGIN
	NEW.desired_servings := NEW.base_servings;

	RETURN NEW;
END;
$$ LANGUAGE plpgsql;
