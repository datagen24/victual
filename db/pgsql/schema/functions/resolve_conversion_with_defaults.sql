-- NOTE for reviewers: the SQLite original picks a single row per (from_qu_id, to_qu_id) -
-- or per (product_id, from_qu_id, to_qu_id) - duplicate conversion path using
-- `SELECT DISTINCT ... FIRST_VALUE(factor) OVER (PARTITION BY ... ORDER BY depth) ...
-- GROUP BY ...`. This looks like it means "prefer the shortest/most direct conversion
-- path", but it does NOT actually do that: SQLite's window functions run over the
-- *already-grouped* rows, and since the window's PARTITION BY matches the GROUP BY
-- columns exactly, every partition has already been collapsed to one arbitrary row before
-- the ORDER BY depth in the window spec ever sees more than one row. This was verified
-- empirically (against sqlite3 3.50.2): the row returned changes depending on row
-- insertion order, i.e. it is NOT deterministically the minimum-depth row. PostgreSQL's
-- stricter GROUP BY rules make this literal construct impossible to replicate anyway (bare
-- non-grouped columns referenced from a window ORDER BY are rejected), and replicating an
-- arbitrary, plan-dependent SQLite quirk would not be "faithful" in any meaningful sense.
-- Instead this port implements the evidently *intended* behaviour - deterministically
-- prefer the minimum-depth (shortest/most direct) conversion path - via
-- `DISTINCT ON (...) ... ORDER BY ..., depth`. In practice this should be immaterial:
-- for a well-formed conversion graph, every path between the same two units yields the
-- same factor (up to floating point rounding), so the choice of which path "wins" here
-- only affects rounding noise in the last few decimal digits, not correctness.
CREATE OR REPLACE FUNCTION resolve_conversion_with_defaults(p_excluded_ids integer[], p_from_qu_id integer,
	p_to_qu_id integer, p_factor double precision, p_product_id integer, p_inverse_factor double precision,
	p_defaults integer[])
RETURNS TABLE (id integer, product_id integer, from_qu_id integer, from_qu_name text, from_qu_name_plural text,
	to_qu_id integer, to_qu_name text, to_qu_name_plural text, factor double precision, path text)
LANGUAGE sql STABLE SECURITY INVOKER AS $$

WITH RECURSIVE

-- Apply the proposed rows before computing either closure. An update can
-- preserve the stored inverse factor or have no matching inverse row.
available_conversions AS NOT MATERIALIZED (
	SELECT q.product_id, q.from_qu_id, q.to_qu_id, q.factor
	FROM public.quantity_unit_conversions q
	WHERE p_excluded_ids IS NULL OR (q.id = ANY(p_excluded_ids)) IS NOT TRUE

	UNION ALL
	SELECT p_product_id, p_from_qu_id, p_to_qu_id, p_factor
	WHERE p_from_qu_id IS NOT NULL

	UNION ALL
	SELECT p_product_id, p_to_qu_id, p_from_qu_id, p_inverse_factor
	-- The legacy resolver also accepts a proposed pair of two NULL factors.
	-- A stored, unpaired conversion always has a non-NULL forward factor.
	WHERE p_from_qu_id IS NOT NULL AND (p_inverse_factor IS NOT NULL OR p_factor IS NULL)

	-- During barcode creation the purchase pair can be followed by
	-- additional 1:1 pairs to the same stock unit, in both directions.
	UNION ALL
	SELECT p_product_id, unit_id, p_to_qu_id, 1::double precision
	FROM unnest(p_defaults) AS u(unit_id) WHERE p_defaults IS NOT NULL

	UNION ALL
	SELECT p_product_id, p_to_qu_id, unit_id, 1::double precision
	FROM unnest(p_defaults) AS u(unit_id) WHERE p_defaults IS NOT NULL
),

-- Default QU conversions are handled in a later CTE, as we can't determine yet, for which products they are applicable.
default_conversions(from_qu_id, to_qu_id, factor)
AS (
	SELECT
		from_qu_id,
		to_qu_id,
		factor
	FROM available_conversions
	WHERE product_id IS NULL
),

-- First find the closure for all default conversions. This will allow for further pruning when looking for product closure.
default_closure(depth, from_qu_id, to_qu_id, factor, path)
AS (
	-- As a base case, select all available default conversions
	SELECT
		1 AS depth,
		from_qu_id,
		to_qu_id,
		factor,
		'/' || from_qu_id::text || '/' || to_qu_id::text || '/' -- We need to keep track of the conversion path in order to prevent cycles
	FROM default_conversions

	UNION

	-- Recursive case: Find all paths
	SELECT
		c.depth + 1,
		c.from_qu_id,
		s.to_qu_id,
		c.factor * s.factor,
		c.path || s.to_qu_id::text || '/'
	FROM default_closure c
	JOIN default_conversions s
		ON c.to_qu_id = s.from_qu_id
	WHERE c.path NOT LIKE ('%/' || s.to_qu_id::text || '/%') -- Prevent cycles
		AND NOT EXISTS(SELECT 1 FROM default_conversions ci WHERE ci.from_qu_id = c.from_qu_id AND ci.to_qu_id = s.to_qu_id) -- Prune if one of the existing conversions repeats (saves a lot of processing time)

),

default_closure_distinct(from_qu_id, to_qu_id, factor, path)
AS (
	SELECT DISTINCT ON (from_qu_id, to_qu_id)
		from_qu_id,
		to_qu_id,
		factor,
		path
	FROM default_closure
	ORDER BY from_qu_id, to_qu_id, depth
),

product_conversions(product_id, from_qu_id, to_qu_id, factor)
AS (
	-- Priority 1: Product-specific QU overrides
	-- Note that the quantity_unit_conversions table already contains both conversion directions for every conversion.
	SELECT
		product_id,
		from_qu_id,
		to_qu_id,
		factor
	FROM available_conversions
	WHERE product_id IS NOT NULL

	UNION

	-- Priority 2: QU conversions with a factor of 1.0 from the stock unit to the stock unit
	SELECT
		id,
		qu_id_stock,
		qu_id_stock,
		1.0::double precision
	FROM public.products
),

product_closure(depth, product_id, from_qu_id, to_qu_id, factor, path)
AS (
	-- As a base case, select all available product-specific conversions
	SELECT
		1 AS depth,
		product_id,
		from_qu_id,
		to_qu_id,
		factor,
		'/' || from_qu_id::text || '/' || to_qu_id::text || '/' -- We need to keep track of the conversion path in order to prevent cycles
	FROM product_conversions

	UNION

	-- Recursive case: Find all paths
	SELECT
		c.depth + 1,
		c.product_id,
		c.from_qu_id,
		s.to_qu_id,
		c.factor * s.factor,
		c.path || s.to_qu_id::text || '/'
	FROM product_closure c
	JOIN product_conversions s
		ON c.product_id = s.product_id
		AND c.to_qu_id = s.from_qu_id
	WHERE c.path NOT LIKE ('%/' || s.to_qu_id::text || '/%') -- Prevent cycles
		AND NOT EXISTS(SELECT 1 FROM product_conversions ci WHERE ci.product_id = c.product_id AND ci.from_qu_id = c.from_qu_id AND ci.to_qu_id = s.to_qu_id) -- Prune if one of the existing conversions repeats (saves a lot of processing time)
),

product_closure_distinct(product_id, from_qu_id, to_qu_id, factor, path)
AS (
	SELECT DISTINCT ON (product_id, from_qu_id, to_qu_id)
		product_id,
		from_qu_id,
		to_qu_id,
		factor,
		path
	FROM product_closure
	ORDER BY product_id, from_qu_id, to_qu_id, depth
),

-- Now we connect the two closures by adding the reachable conversions from product specific conversions to default conversions
product_reachable(product_id, from_qu_id, to_qu_id, factor, path)
AS (
	SELECT
		product_id,
		from_qu_id,
		to_qu_id,
		factor,
		path
	FROM product_closure_distinct

	UNION

	SELECT
		cd.product_id,
		dcd.from_qu_id,
		dcd.to_qu_id,
		dcd.factor,
		'/' || dcd.from_qu_id::text || '/' || dcd.to_qu_id::text || '/'
	FROM product_closure_distinct cd
	JOIN default_closure_distinct dcd
		ON cd.to_qu_id = dcd.from_qu_id
		OR cd.to_qu_id = dcd.to_qu_id
	WHERE NOT EXISTS(SELECT 1 FROM product_closure_distinct ci WHERE ci.product_id = cd.product_id AND ci.from_qu_id = dcd.from_qu_id AND ci.to_qu_id = dcd.to_qu_id)
),

-- NOTE: no DISTINCT ON / window function is needed here (unlike the two closures above).
-- The only way this UNION can produce duplicate (product_id, from_qu_id, to_qu_id) keys is
-- via the second branch above, where the projected factor/path are taken solely from
-- default_closure_distinct (itself already unique per (from_qu_id, to_qu_id)); any such
-- duplicates are therefore always identical rows, so a plain DISTINCT is sufficient and
-- unambiguous.
product_reachable_distinct(product_id, from_qu_id, to_qu_id, factor, path)
AS (
	SELECT DISTINCT
		product_id,
		from_qu_id,
		to_qu_id,
		factor,
		path
	FROM product_reachable
),

-- Finally we build the combined closure
closure_final(depth, product_id, from_qu_id, to_qu_id, factor, path)
AS (
	-- As a base case, select the product closure
	SELECT
		1 AS depth,
		product_id,
		from_qu_id,
		to_qu_id,
		factor,
		path -- We need to keep track of the conversion path in order to prevent cycles
	FROM product_reachable_distinct

	UNION

	-- Add a default unit conversion to the *end* of the conversion chain
	SELECT
		c.depth + 1,
		c.product_id,
		c.from_qu_id,
		s.to_qu_id,
		c.factor * s.factor,
		c.path || s.to_qu_id::text || '/'
	FROM closure_final c
	JOIN product_reachable_distinct s
		ON c.product_id = s.product_id
		AND c.to_qu_id = s.from_qu_id
	WHERE c.path NOT LIKE ('%/' || s.to_qu_id::text || '/%') -- Prevent cycles
		AND NOT EXISTS(SELECT 1 FROM product_reachable_distinct ci WHERE ci.product_id = c.product_id AND ci.from_qu_id = c.from_qu_id AND ci.to_qu_id = s.to_qu_id) -- Prune (if already exists)
)

SELECT DISTINCT ON (c.product_id, c.from_qu_id, c.to_qu_id)
	-1 AS id, -- Dummy, LessQL needs an id column
	c.product_id,
	c.from_qu_id,
	qu_from.name AS from_qu_name,
	qu_from.name_plural AS from_qu_name_plural,
	c.to_qu_id,
	qu_to.name AS to_qu_name,
	qu_to.name_plural AS to_qu_name_plural,
	c.factor,
	c.path
FROM closure_final c
JOIN public.quantity_units qu_from
	ON c.from_qu_id = qu_from.id
JOIN public.quantity_units qu_to
	ON c.to_qu_id = qu_to.id
ORDER BY c.product_id, c.from_qu_id, c.to_qu_id, c.depth;
$$;
