-- Before the cut-over at 0322: baseline.
CREATE OR REPLACE TRIGGER cascade_change_qu_id_stock2 BEFORE UPDATE ON products
FOR EACH ROW WHEN (NEW.qu_id_stock != OLD.qu_id_stock)
EXECUTE FUNCTION trg_cascade_change_qu_id_stock2();
