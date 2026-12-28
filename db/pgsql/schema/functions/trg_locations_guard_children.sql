-- Before the cut-over at 0322: 0273.
--
-- The same lock, for the same reason one turn further round: this guard reads the rows that
-- the other trigger writes. Without it a delete and a concurrent insert of a child under the
-- row being deleted both see a tree the other has not changed yet, the delete finds no
-- children and the insert finds a parent, and the child outlives its parent.
CREATE OR REPLACE FUNCTION trg_locations_guard_children() RETURNS TRIGGER AS $$
BEGIN
	PERFORM pg_advisory_xact_lock(273, 1);

	IF EXISTS (SELECT 1 FROM locations WHERE parent_location_id = OLD.id) THEN
		RAISE EXCEPTION 'Location has child locations';
	END IF;

	RETURN OLD;
END;
$$ LANGUAGE plpgsql;
