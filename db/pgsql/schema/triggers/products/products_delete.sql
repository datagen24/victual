-- Before the cut-over at 0322: baseline.
CREATE OR REPLACE TRIGGER products_DELETE AFTER DELETE ON products
FOR EACH ROW EXECUTE FUNCTION trg_products_DELETE();
