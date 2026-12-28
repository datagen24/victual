-- Before the cut-over at 0322: baseline.
CREATE OR REPLACE TRIGGER cascade_chore_removal AFTER DELETE ON chores
FOR EACH ROW EXECUTE FUNCTION trg_cascade_chore_removal();
