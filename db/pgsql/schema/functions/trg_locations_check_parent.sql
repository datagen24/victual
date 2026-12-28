-- Before the cut-over at 0322: 0273.
--
-- Cycles and depth, on the one column that can create either.
--
-- The depth arithmetic is about the whole subtree, not about the row being written: moving a
-- three-deep branch under a node that is already three deep has to be refused even though the
-- row itself only moves one level. `subtree_height` is 0 for a leaf and for a row that does
-- not exist yet, which is why an INSERT needs no separate branch.
--
-- WHY IT TAKES A LOCK BEFORE IT LOOKS. A guard that reads the tree and then writes to it is
-- only correct if no other transaction is doing the same thing at the same time, and two
-- concurrent re-parentings touch different rows, so nothing in the engine makes them wait for
-- each other. Measured on PostgreSQL 16.13 before this lock existed: two connections, one
-- setting A's parent to B and the other setting B's parent to A, each read the tree as it was
-- before the other wrote, each found no cycle, and both committed. The result is a two-node
-- cycle -- and because the view descends from roots, neither row is reachable from one any
-- more, so A and B vanish from locations_resolved entirely. They disappear from every picker,
-- from the locations list, and from the parent select that would let someone undo it.
--
-- The lock is advisory rather than a row lock because what has to be serialised is the *shape
-- of the tree*, which is not any one row: the rows a check reads are not the rows it writes.
-- It is held to the end of the transaction and taken on every parent write, so the checks
-- below run one at a time. Locations are a few dozen rows edited by hand, so serialising every
-- hierarchy write costs nothing worth measuring. The two-argument form is keyed on this
-- migration's number, leaving the rest of the keyspace to whatever needs it next.
--
-- This function must stay VOLATILE (which is the default, and why no volatility is declared),
-- and the lock is only half the fix without it. A statement that blocks on the lock took its
-- snapshot when it started, which is before the transaction it waits for committed -- so
-- being let through is not the same as being told what happened meanwhile. What closes that
-- gap is volatility: a VOLATILE function takes a fresh snapshot for each query it runs, so
-- the reads below see the write this statement waited for. Marked STABLE they would use the
-- calling statement's snapshot instead and the lock would serialise the checks while handing
-- each of them the same stale answer. Measured on PostgreSQL 16.13 with the lock in place and
-- this function marked STABLE: the second re-parenting waits the full 2.5 seconds and is then
-- accepted, committing exactly the cycle the lock was added to prevent.
--
-- .devtools/pgsql/nested-locations-tests.php case 10 holds both halves: it blocks a second
-- connection's UPDATE, commits the first from another process while that statement is still
-- waiting, and requires the same waiting statement to come back refused.
CREATE OR REPLACE FUNCTION trg_locations_check_parent() RETURNS TRIGGER AS $$
DECLARE
	parent_level INTEGER;
	subtree_height INTEGER;
BEGIN
	PERFORM pg_advisory_xact_lock(273, 1);

	IF NEW.parent_location_id IS NULL THEN
		RETURN NEW;
	END IF;

	IF NEW.parent_location_id = NEW.id THEN
		RAISE EXCEPTION 'Recursive nested location detected';
	END IF;

	IF EXISTS (
		SELECT 1
		FROM locations_resolved lr
		WHERE lr.ancestor_location_id = NEW.id
			AND lr.descendant_location_id = NEW.parent_location_id
	) THEN
		RAISE EXCEPTION 'Recursive nested location detected';
	END IF;

	-- NULL when the parent id answers to no row. There is no foreign key here, by design, so
	-- that stays possible; treating the missing parent as a root is the conservative reading
	-- and still bounds the depth.
	SELECT COALESCE(MAX(lr.depth), 0) INTO parent_level
	FROM locations_resolved lr
	WHERE lr.descendant_location_id = NEW.parent_location_id;

	SELECT COALESCE(MAX(lr.depth), 0) INTO subtree_height
	FROM locations_resolved lr
	WHERE lr.ancestor_location_id = NEW.id;

	IF parent_level + 1 + subtree_height > hierarchy_depth_limit() - 1 THEN
		RAISE EXCEPTION 'Location nesting depth limit exceeded';
	END IF;

	RETURN NEW;
END;
$$ LANGUAGE plpgsql;
