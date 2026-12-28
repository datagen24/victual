-- Before the cut-over at 0322: baseline.
CREATE OR REPLACE TRIGGER prevent_empty_userfields_INS AFTER INSERT ON userfield_values
FOR EACH ROW EXECUTE FUNCTION trg_prevent_empty_userfields_ins();
