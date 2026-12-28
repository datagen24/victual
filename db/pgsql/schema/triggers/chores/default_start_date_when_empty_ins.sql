-- Before the cut-over at 0322: baseline.
CREATE OR REPLACE TRIGGER default_start_date_when_empty_INS BEFORE INSERT ON chores
FOR EACH ROW EXECUTE FUNCTION trg_default_start_date_when_empty_ins();
