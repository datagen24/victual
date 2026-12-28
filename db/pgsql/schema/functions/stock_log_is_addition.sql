-- Before the cut-over at 0322: 0304.
--
-- An addition booking introduces a lot. stock-edit-new also does when it raises a row, but only
-- a lineage-aware writer knows that; legacy history treats it as a movement of the family's lot.
CREATE OR REPLACE FUNCTION stock_log_is_addition(p_type TEXT, p_amount DOUBLE PRECISION) RETURNS BOOLEAN
LANGUAGE sql IMMUTABLE AS $$
	SELECT p_type IN ('purchase', 'self-production') OR (p_type = 'inventory-correction' AND p_amount > 0)
$$;
