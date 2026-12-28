-- Before the cut-over at 0322: baseline.
CREATE OR REPLACE TRIGGER cascade_userfield_removal AFTER DELETE ON userfields
FOR EACH ROW EXECUTE FUNCTION trg_cascade_userfield_removal();
