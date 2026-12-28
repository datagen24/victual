-- Before the cut-over at 0322: baseline.
CREATE OR REPLACE TRIGGER update_internal_recipe AFTER UPDATE ON meal_plan
FOR EACH ROW EXECUTE FUNCTION trg_update_internal_recipe();
