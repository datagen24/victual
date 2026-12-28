-- Before the cut-over at 0322: baseline.
CREATE OR REPLACE TRIGGER recipes_desired_servings_default BEFORE INSERT ON recipes
FOR EACH ROW EXECUTE FUNCTION trg_recipes_desired_servings_default();
