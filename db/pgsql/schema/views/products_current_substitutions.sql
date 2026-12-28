-- Before the cut-over at 0322: baseline, 0300, 0301.
-- @depends: products_resolved, products_view, stock_current, stock_next_use
CREATE OR REPLACE VIEW products_current_substitutions AS

/*
	When a parent product is not in stock itself,
	any sub product (the next based on the default consume rule) should be used

	This view lists all parent products and in the column "product_id_effective" either itself,
	when the corresponding parent product is currently in stock itself, or otherwise the next sub product to use
*/

SELECT
	-1 AS "-1", -- Dummy
	p_sub.id AS parent_product_id,
	CASE WHEN p_sub.has_sub_products = 1 THEN
		CASE WHEN COALESCE(sc.amount, 0) = 0 THEN -- Parent product itself is currently not in stock => use the next convertible sub product
			(
			SELECT x_snu.product_id
			FROM products_resolved x_pr
			JOIN stock_next_use x_snu
				ON x_pr.sub_product_id = x_snu.product_id
			JOIN products x_p_sub
				ON x_p_sub.id = x_pr.sub_product_id
			-- Fix for issue #629: a sub product is admitted as a candidate only when its
			-- own stock unit resolves from the parent's own stock unit through
			-- cache__quantity_unit_conversions_resolved at a positive factor - the same
			-- admissibility rule the consume side applies
			-- (StockService::SubstitutionAwareProductIdWhereClause(), maintainer decision
			-- D4, issue #553). Excluded here, never counted 1:1 downstream in
			-- recipes_pos_resolved.
			JOIN cache__quantity_unit_conversions_resolved x_qucr
				ON x_qucr.product_id = x_pr.sub_product_id
				AND x_qucr.from_qu_id = p_sub.qu_id_stock
				AND x_qucr.to_qu_id = x_p_sub.qu_id_stock
				-- qucr.factor is declared TEXT (db/pgsql/baseline/01_tables.sql), so an
				-- explicit CAST(... AS NUMERIC) is needed for `> 0` to type-check at all -
				-- same cast SubstitutionAwareProductIdWhereClause() and
				-- migrations/0298.pgsql.sql use.
				AND CAST(x_qucr.factor AS NUMERIC) > 0
			WHERE x_pr.parent_product_id = p_sub.id
				AND x_pr.parent_product_id != x_pr.sub_product_id
			ORDER BY x_snu.priority DESC, x_snu.open DESC, x_snu.best_before_date ASC, x_snu.purchased_date ASC
			LIMIT 1
			)
		ELSE -- Parent product itself is currently in stock => use it
			p_sub.id
		END
	END AS product_id_effective
FROM products_view p
JOIN products_resolved pr
	ON p.id = pr.parent_product_id
JOIN products_view p_sub
	ON pr.sub_product_id = p_sub.id
JOIN stock_current sc
	ON p_sub.id = sc.product_id
WHERE p_sub.has_sub_products = 1;
