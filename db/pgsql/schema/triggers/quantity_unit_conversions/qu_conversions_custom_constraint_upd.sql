-- Before the cut-over at 0322: baseline.
CREATE OR REPLACE TRIGGER qu_conversions_custom_constraint_UPD BEFORE UPDATE ON quantity_unit_conversions
FOR EACH ROW EXECUTE FUNCTION trg_qu_conversions_custom_constraint_UPD();
