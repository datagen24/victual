-- Before the cut-over at 0322: 0283.
CREATE OR REPLACE TRIGGER retire_product_labels BEFORE DELETE ON products
FOR EACH ROW EXECUTE FUNCTION retire_product_labels();
