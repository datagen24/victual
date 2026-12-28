-- Before the cut-over at 0322: 0279, 0301.
-- @depends: products_resolved, stock_current
--
-- CANDIDATES VIEW. "What on hand will do where this product is called for" -- the new
-- question the plan poses against products_current_substitutions' "what should be used
-- instead of this parent" -- has a different shape: several candidates per product, not one,
-- each with a reason. Both sources of substitutability are unioned here (the plan's own
-- instruction: "the view can union both") without disturbing the existing parent/child
-- mechanism, which stays exactly as products_current_substitutions and products_resolved
-- already define it. `direction` distinguishes a directed edge from the shared-parent case for
-- API/UI display.
--
-- The directed branch excludes a pair products_resolved already carries: nothing stops a
-- directed edge X -> P from being added where X already is P's sub product (there is no
-- relationship between product_substitutions and parent_product_id), and without this
-- exclusion the UNION below would not dedupe it -- the two branches produce the same
-- (from, to) pair with a different `direction`, so both rows would survive and P's candidates
-- would list X twice, once for each reason it qualifies.
--
-- Stock is read through stock_current directly, joined on from_product_id, not through
-- products_resolved to a parent: stock_current already carries one row per product on its
-- own account, sub products included -- 04_views_l1a.sql's own second UNION half, keyed by
-- `pr.sub_product_id AS product_id`, is exactly a sub product's un-rolled-up amount, which is
-- what a candidate's own stock means here. Joining through the parent instead (an earlier
-- version of this migration did) reads the *parent's* rolled-up amount for every
-- `shared_parent` candidate, which is wrong for the same reason a sub product having its own
-- row in stock_current at all is easy to miss reading that view for the first time. Not
-- stock_next_use, for a separate reason: it carries one row per physical stock entry, so
-- joining it straight to from_product_id would multiply a candidate row per stock entry the
-- way products_current_substitutions avoids only by ending in a single-row LIMIT 1.
CREATE OR REPLACE VIEW product_substitutions_resolved AS

WITH edges(from_product_id, to_product_id, direction) AS (

	SELECT
		ps.from_product_id,
		ps.to_product_id,
		'directed' AS direction
	FROM product_substitutions ps
	WHERE NOT EXISTS (
		SELECT 1
		FROM products_resolved pr
		WHERE pr.sub_product_id = ps.from_product_id
			AND pr.parent_product_id = ps.to_product_id
	)

	UNION

	SELECT
		pr.sub_product_id AS from_product_id,
		pr.parent_product_id AS to_product_id,
		'shared_parent' AS direction
	FROM products_resolved pr
	WHERE pr.sub_product_id != pr.parent_product_id
)

SELECT
	1 AS id, -- Dummy, LessQL needs an id column
	e.to_product_id,
	e.from_product_id,
	e.direction,
	COALESCE(sc.amount, 0) AS from_product_amount_in_stock,
	sc.best_before_date AS from_product_best_before_date
FROM edges e
LEFT JOIN stock_current sc
	ON sc.product_id = e.from_product_id;
