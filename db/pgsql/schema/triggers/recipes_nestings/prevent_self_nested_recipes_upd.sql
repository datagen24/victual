-- Before the cut-over at 0322: baseline.
CREATE OR REPLACE TRIGGER prevent_self_nested_recipes_UPD BEFORE UPDATE ON recipes_nestings
FOR EACH ROW EXECUTE FUNCTION trg_prevent_self_nested_recipes_upd();
