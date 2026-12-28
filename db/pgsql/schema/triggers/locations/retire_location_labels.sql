-- Before the cut-over at 0322: 0269.
CREATE OR REPLACE TRIGGER retire_location_labels BEFORE DELETE ON locations
FOR EACH ROW EXECUTE FUNCTION retire_location_labels();
