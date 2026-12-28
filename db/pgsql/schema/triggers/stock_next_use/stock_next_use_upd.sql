-- Before the cut-over at 0322: baseline, 0301.
CREATE OR REPLACE TRIGGER stock_next_use_UPD INSTEAD OF UPDATE ON stock_next_use
FOR EACH ROW EXECUTE FUNCTION trg_stock_next_use_UPD();
