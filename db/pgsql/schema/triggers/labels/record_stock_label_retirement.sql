-- Before the cut-over at 0322: 0303.
CREATE OR REPLACE TRIGGER record_stock_label_retirement AFTER UPDATE OF retired_at ON labels
FOR EACH ROW WHEN (OLD.retired_at IS NULL AND NEW.retired_at IS NOT NULL AND NEW.kind = 'stock_entry')
EXECUTE FUNCTION record_stock_label_retirement();
