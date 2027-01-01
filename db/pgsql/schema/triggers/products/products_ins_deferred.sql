CREATE CONSTRAINT TRIGGER products_ins_deferred AFTER INSERT ON products
DEFERRABLE INITIALLY IMMEDIATE
FOR EACH ROW WHEN ((NULLIF(current_setting('victual.barcode_product_name', true), '') = NEW.name) IS TRUE)
EXECUTE FUNCTION trg_products_INS();
