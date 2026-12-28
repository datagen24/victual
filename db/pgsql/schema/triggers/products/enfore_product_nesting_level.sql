-- Before the cut-over at 0322: baseline, 0277.
CREATE OR REPLACE TRIGGER enfore_product_nesting_level BEFORE INSERT OR UPDATE ON products
FOR EACH ROW EXECUTE FUNCTION trg_enfore_product_nesting_level();
