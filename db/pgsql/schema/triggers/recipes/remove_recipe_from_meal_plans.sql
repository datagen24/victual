-- Before the cut-over at 0322: baseline.
CREATE OR REPLACE TRIGGER remove_recipe_from_meal_plans AFTER DELETE ON recipes
FOR EACH ROW EXECUTE FUNCTION trg_remove_recipe_from_meal_plans();
