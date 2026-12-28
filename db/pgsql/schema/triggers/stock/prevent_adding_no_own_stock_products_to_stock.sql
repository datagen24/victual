-- Before the cut-over at 0322: baseline.
CREATE OR REPLACE TRIGGER prevent_adding_no_own_stock_products_to_stock AFTER INSERT ON stock
FOR EACH ROW EXECUTE FUNCTION trg_prevent_adding_no_own_stock_products_to_stock();
