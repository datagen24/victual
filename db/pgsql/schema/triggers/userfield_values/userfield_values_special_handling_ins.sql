-- Before the cut-over at 0322: baseline.
CREATE OR REPLACE TRIGGER userfield_values_special_handling_INS AFTER INSERT ON userfield_values
FOR EACH ROW EXECUTE FUNCTION trg_userfield_values_special_handling_ins();
