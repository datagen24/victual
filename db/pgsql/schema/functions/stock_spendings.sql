-- Issue #1165. Uses products_price_history for the effective amount and price of each booking.
-- The HTTP page checks STOCK_VIEW and STOCK_PRICES_VIEW before calling this function.
-- A group filter with a NULL id selects ungrouped products. A NULL end date leaves the range open.
CREATE OR REPLACE FUNCTION stock_spendings(
	p_start_date DATE,
	p_end_date DATE,
	p_group_by TEXT,
	p_filter_product_group BOOLEAN,
	p_product_group_id INTEGER
)
RETURNS TABLE (id INTEGER, name TEXT, group_id INTEGER, group_name TEXT, total DOUBLE PRECISION)
LANGUAGE sql STABLE SECURITY INVOKER AS $$
	WITH purchases AS NOT MATERIALIZED (
		SELECT p.id AS product_id, p.name AS product_name, p.product_group_id,
			pph.shopping_location_id, pph.amount * pph.price AS cost
		FROM public.products_price_history pph
		JOIN public.products p ON p.id = pph.product_id
		WHERE pph.transaction_type <> 'self-production'
			AND pph.purchased_date >= p_start_date
			AND (p_end_date IS NULL OR pph.purchased_date <= p_end_date)
	)
	SELECT p.product_id, p.product_name, pg.id, pg.name, SUM(p.cost)
	FROM purchases p
	LEFT JOIN public.product_groups pg ON pg.id = p.product_group_id
	WHERE p_group_by = 'product'
		AND (NOT p_filter_product_group OR CASE
			WHEN p_product_group_id IS NULL THEN pg.id IS NULL
			ELSE pg.id = p_product_group_id
		END)
	GROUP BY p.product_id, p.product_name, pg.id, pg.name

	UNION ALL

	SELECT pg.id, pg.name, NULL::INTEGER, NULL::TEXT, SUM(p.cost)
	FROM purchases p
	LEFT JOIN public.product_groups pg ON pg.id = p.product_group_id
	WHERE p_group_by = 'productgroup'
	GROUP BY pg.id, pg.name

	UNION ALL

	SELECT sl.id, sl.name, NULL::INTEGER, NULL::TEXT, SUM(p.cost)
	FROM purchases p
	LEFT JOIN public.shopping_locations sl ON sl.id = p.shopping_location_id
	WHERE p_group_by = 'store'
	GROUP BY sl.id, sl.name;
$$;
