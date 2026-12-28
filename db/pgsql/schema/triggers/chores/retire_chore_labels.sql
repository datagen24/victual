-- Before the cut-over at 0322: 0283.
CREATE OR REPLACE TRIGGER retire_chore_labels BEFORE DELETE ON chores
FOR EACH ROW EXECUTE FUNCTION retire_chore_labels();
