-- Before the cut-over at 0322: 0283.
CREATE OR REPLACE TRIGGER retire_battery_labels BEFORE DELETE ON batteries
FOR EACH ROW EXECUTE FUNCTION retire_battery_labels();
