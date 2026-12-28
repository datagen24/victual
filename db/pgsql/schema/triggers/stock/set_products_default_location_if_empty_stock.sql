-- Before the cut-over at 0322: baseline.
CREATE OR REPLACE TRIGGER set_products_default_location_if_empty_stock BEFORE INSERT ON stock
FOR EACH ROW EXECUTE FUNCTION trg_set_products_default_location_if_empty_stock();
