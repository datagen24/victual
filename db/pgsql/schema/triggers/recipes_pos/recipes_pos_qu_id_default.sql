-- Before the cut-over at 0322: baseline.
CREATE OR REPLACE TRIGGER recipes_pos_qu_id_default BEFORE INSERT ON recipes_pos
FOR EACH ROW EXECUTE FUNCTION trg_recipes_pos_qu_id_default();
