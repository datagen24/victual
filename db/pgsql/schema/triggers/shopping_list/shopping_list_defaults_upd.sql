-- Before the cut-over at 0322: baseline.
CREATE OR REPLACE TRIGGER shopping_list_defaults_UPD BEFORE UPDATE ON shopping_list
FOR EACH ROW EXECUTE FUNCTION trg_shopping_list_defaults_UPD();
