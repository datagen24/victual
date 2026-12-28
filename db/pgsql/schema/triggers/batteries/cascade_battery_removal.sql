-- Before the cut-over at 0322: baseline.
CREATE OR REPLACE TRIGGER cascade_battery_removal AFTER DELETE ON batteries
FOR EACH ROW EXECUTE FUNCTION trg_cascade_battery_removal();
