-- Before the cut-over at 0322: baseline, 0292, 0309.
CREATE OR REPLACE TRIGGER stock_log_DEL AFTER DELETE ON stock_log
REFERENCING OLD TABLE AS stock_log_old_rows
FOR EACH STATEMENT EXECUTE FUNCTION trg_stock_log_DEL();
