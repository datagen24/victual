-- Before the cut-over at 0322: baseline.
--
-- ---------------------------------------------------------------------------------------
-- remove_recipe_from_meal_plans
-- ---------------------------------------------------------------------------------------
-- CREATE TRIGGER remove_recipe_from_meal_plans AFTER DELETE ON recipes
-- BEGIN
-- 	DELETE FROM meal_plan
-- 	WHERE recipe_id = OLD.id;
-- END;
CREATE OR REPLACE FUNCTION trg_remove_recipe_from_meal_plans() RETURNS TRIGGER AS $$
BEGIN
	DELETE FROM meal_plan
	WHERE recipe_id = OLD.id;

	RETURN NULL;
END;
$$ LANGUAGE plpgsql;
