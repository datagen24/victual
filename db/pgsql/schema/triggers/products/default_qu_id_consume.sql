-- Before the cut-over at 0322: baseline.
CREATE OR REPLACE TRIGGER default_qu_id_consume BEFORE INSERT ON products
FOR EACH ROW EXECUTE FUNCTION trg_default_qu_id_consume();
