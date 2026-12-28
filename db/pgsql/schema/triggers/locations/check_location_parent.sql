-- Before the cut-over at 0322: 0273.
CREATE OR REPLACE TRIGGER check_location_parent BEFORE INSERT OR UPDATE OF parent_location_id ON locations
FOR EACH ROW EXECUTE FUNCTION trg_locations_check_parent();
