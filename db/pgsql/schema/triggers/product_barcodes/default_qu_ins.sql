-- Before the cut-over at 0322: baseline.
CREATE OR REPLACE TRIGGER default_qu_INS BEFORE INSERT ON product_barcodes
FOR EACH ROW EXECUTE FUNCTION trg_default_qu_INS();
