-- Before the cut-over at 0322: baseline.
CREATE OR REPLACE TRIGGER prevent_infinite_nested_recipes_UPD BEFORE UPDATE ON recipes_nestings
FOR EACH ROW EXECUTE FUNCTION trg_prevent_infinite_nested_recipes_upd();
