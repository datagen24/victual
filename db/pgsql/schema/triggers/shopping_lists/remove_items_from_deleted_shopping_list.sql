-- Before the cut-over at 0322: baseline.
CREATE OR REPLACE TRIGGER remove_items_from_deleted_shopping_list AFTER DELETE ON shopping_lists
FOR EACH ROW EXECUTE FUNCTION trg_remove_items_from_deleted_shopping_list();
