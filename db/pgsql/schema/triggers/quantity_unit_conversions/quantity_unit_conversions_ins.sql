-- Before the cut-over at 0322: baseline.
CREATE OR REPLACE TRIGGER quantity_unit_conversions_INS AFTER INSERT ON quantity_unit_conversions
FOR EACH ROW EXECUTE FUNCTION trg_quantity_unit_conversions_INS();
