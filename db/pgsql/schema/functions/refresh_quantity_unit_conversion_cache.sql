-- Before the cut-over at 0322: 0318.
--
-- Rebuilds the cache rows for every path through unit a or unit b and refuses the write when the
-- resolver overflows or underflows, or a rebuilt factor or a chain of global conversions through
-- a or b falls outside the rule.
CREATE OR REPLACE FUNCTION refresh_quantity_unit_conversion_cache(a INTEGER, b INTEGER) RETURNS VOID AS $$
BEGIN
	PERFORM public.refresh_conversion_paths(a, b, NULL);
END;
$$ LANGUAGE plpgsql;
