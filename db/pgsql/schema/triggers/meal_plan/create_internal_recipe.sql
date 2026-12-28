-- Before the cut-over at 0322: baseline.
CREATE OR REPLACE TRIGGER create_internal_recipe AFTER INSERT ON meal_plan
FOR EACH ROW EXECUTE FUNCTION trg_create_internal_recipe();
