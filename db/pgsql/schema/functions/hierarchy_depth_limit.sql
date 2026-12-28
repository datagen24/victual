-- Before the cut-over at 0322: 0273.
--
-- The one place the cap is written down. Plan 08 question 5 asked for a constant shared with
-- plan 07, and it has to live in the database rather than in PHP: /objects/locations writes
-- reach the row through GenericEntityApiController with no service in between, so a PHP
-- constant would be a second copy the API never consults. Plan 07's product nesting guard
-- calls this same function when it is written.
--
-- It counts *nodes in a chain*, not edges: 6 means a root and five generations below it, so
-- the deepest level (0 at a root) is 5. The real layout plan 08 question 5 was confirmed
-- against is Floor / Room / SubSpace / Shelf — four — so this leaves two spare, and depth
-- carries no meaning of its own: level 3 is a freezer in one branch and a cabinet in another.
CREATE OR REPLACE FUNCTION hierarchy_depth_limit() RETURNS INTEGER
	LANGUAGE sql IMMUTABLE PARALLEL SAFE
	AS $$ SELECT 6 $$;
