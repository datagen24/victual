-- Before the cut-over at 0322: baseline.
CREATE OR REPLACE TRIGGER stock_log_INS AFTER INSERT ON stock_log
FOR EACH ROW EXECUTE FUNCTION trg_stock_log_INS();
