-- Before the cut-over at 0322: baseline.
CREATE OR REPLACE TRIGGER enforce_parent_product_id_null_when_empty_INS BEFORE INSERT ON products
FOR EACH ROW EXECUTE FUNCTION trg_enforce_parent_product_id_null_when_empty_INS();
