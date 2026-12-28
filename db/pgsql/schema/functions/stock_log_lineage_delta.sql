-- Before the cut-over at 0322: 0304.
--
-- A booking's signed effect on its family's quantity, as invariant I3 counts it.
CREATE OR REPLACE FUNCTION stock_log_lineage_delta(p_type TEXT, p_amount DOUBLE PRECISION) RETURNS DOUBLE PRECISION
LANGUAGE sql IMMUTABLE AS $$
	SELECT CASE p_type
		WHEN 'stock-edit-old' THEN -p_amount
		WHEN 'product-opened' THEN 0
		WHEN 'stock-measured-new' THEN 0
		WHEN 'stock-measured-old' THEN 0
		ELSE p_amount END
$$;
