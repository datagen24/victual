-- Before the cut-over at 0322: baseline.
CREATE OR REPLACE TRIGGER set_products_default_location_if_empty_stock_log BEFORE INSERT ON stock_log
FOR EACH ROW EXECUTE FUNCTION trg_set_products_default_location_if_empty_stock_log();
