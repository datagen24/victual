-- Before the cut-over at 0322: baseline.
CREATE OR REPLACE TRIGGER prevent_internal_meal_plan_section_removal BEFORE DELETE ON meal_plan_sections
FOR EACH ROW EXECUTE FUNCTION trg_prevent_internal_meal_plan_section_removal();
