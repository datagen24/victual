-- Before the cut-over at 0322: baseline.
CREATE OR REPLACE TRIGGER products_default_qu_conversions_INS AFTER INSERT ON products
FOR EACH ROW EXECUTE FUNCTION trg_products_default_qu_conversions_INS();
