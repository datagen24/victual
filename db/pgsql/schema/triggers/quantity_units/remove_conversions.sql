-- Before the cut-over at 0322: baseline.
CREATE OR REPLACE TRIGGER remove_conversions AFTER DELETE ON quantity_units
FOR EACH ROW EXECUTE FUNCTION trg_remove_conversions();
