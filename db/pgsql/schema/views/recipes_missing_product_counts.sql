-- Before the cut-over at 0322: baseline, 0301.
-- @depends: recipes_pos_resolved
--
-- NOTE for reviewers: COUNT(*) is PostgreSQL BIGINT, not INTEGER like in SQLite (Hazard 8).
-- Cast back to INTEGER so missing_products_count keeps serialising as a plain JSON integer.
CREATE OR REPLACE VIEW recipes_missing_product_counts AS
SELECT
	recipe_id,
	CAST(COUNT(*) AS INTEGER) AS missing_products_count
FROM recipes_pos_resolved
WHERE need_fulfilled = 0
GROUP BY recipe_id;
