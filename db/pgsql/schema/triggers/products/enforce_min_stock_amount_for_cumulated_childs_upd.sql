-- Before the cut-over at 0322: baseline.
CREATE OR REPLACE TRIGGER enforce_min_stock_amount_for_cumulated_childs_UPD AFTER UPDATE ON products
FOR EACH ROW EXECUTE FUNCTION trg_enforce_min_stock_amount_for_cumulated_childs_UPD();
