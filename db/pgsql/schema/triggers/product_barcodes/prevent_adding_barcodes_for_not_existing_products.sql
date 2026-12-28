-- Before the cut-over at 0322: baseline.
CREATE OR REPLACE TRIGGER prevent_adding_barcodes_for_not_existing_products AFTER INSERT ON product_barcodes
FOR EACH ROW EXECUTE FUNCTION trg_prevent_adding_barcodes_for_not_existing_products();
