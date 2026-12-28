-- Before the cut-over at 0322: 0273.
CREATE OR REPLACE TRIGGER guard_location_children BEFORE DELETE ON locations
FOR EACH ROW EXECUTE FUNCTION trg_locations_guard_children();
