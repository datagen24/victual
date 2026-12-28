-- Before the cut-over at 0322: 0283.
CREATE OR REPLACE TRIGGER retire_recipe_labels BEFORE DELETE ON recipes
FOR EACH ROW EXECUTE FUNCTION retire_recipe_labels();
