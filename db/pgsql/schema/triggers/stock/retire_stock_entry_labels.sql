-- Before the cut-over at 0322: 0283.
CREATE OR REPLACE TRIGGER retire_stock_entry_labels BEFORE DELETE ON stock
FOR EACH ROW EXECUTE FUNCTION retire_stock_entry_labels();
