-- Before the cut-over at 0322: baseline.
CREATE OR REPLACE TRIGGER cascade_product_removal AFTER DELETE ON products
FOR EACH ROW EXECUTE FUNCTION trg_cascade_product_removal();
