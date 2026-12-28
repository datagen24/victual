-- Before the cut-over at 0322: 0303.
CREATE OR REPLACE TRIGGER guard_stock_label_retirement_history BEFORE UPDATE OR DELETE ON stock_label_retirements
FOR EACH ROW EXECUTE FUNCTION guard_stock_label_retirement_history();
