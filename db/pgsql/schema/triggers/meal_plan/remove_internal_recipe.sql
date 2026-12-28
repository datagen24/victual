-- Before the cut-over at 0322: baseline.
CREATE OR REPLACE TRIGGER remove_internal_recipe AFTER DELETE ON meal_plan
FOR EACH ROW EXECUTE FUNCTION trg_remove_internal_recipe();
