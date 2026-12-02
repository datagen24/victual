-- Scaling bounds for the recipe fulfillment views (issue #1159). GET
-- /api/recipes/fulfillment, which the MCP server reads, returns recipes_resolved, and
-- recipes_resolved reads every view below it for each ingredient's stock.
--
-- The generated ledger has no recipes, so this file adds 25, each with six ingredients
-- drawn from the generated products, inside its own transaction. The growth step is the
-- stock ledger's, as in 001: recipe fulfillment is read from stock, and stock is what grows
-- with use. The recipe count stays fixed.

BEGIN;

\ir ../lib/scaling.sql

SELECT plan(6);

INSERT INTO recipes (name, base_servings, desired_servings, type)
SELECT 'Scaling recipe ' || r, 2, 2, 'normal'
FROM generate_series(1, 25) r;

INSERT INTO recipes_pos (recipe_id, product_id, amount, qu_id)
SELECT r.id, p.id, 1 + (r.id + p.id) % 3, p.qu_id_stock
FROM recipes r
CROSS JOIN LATERAL (
	SELECT id, qu_id_stock
	FROM products
	WHERE parent_product_id IS NULL
	ORDER BY (id * 7 + r.id * 13) % 97, id
	LIMIT 6
) p
WHERE r.name LIKE 'Scaling recipe %';

SELECT ok(
	(SELECT COUNT(*) FROM recipes_pos rp JOIN recipes r ON r.id = rp.recipe_id WHERE r.name LIKE 'Scaling recipe %') = 150
		AND (SELECT COUNT(*) FROM stock_log) >= 2000,
	'The fixture holds 25 recipes of six ingredients over a generated ledger of at least 2,000 rows'
);

SELECT pg_temp.scales_linearly('recipes_resolved', 'SELECT * FROM recipes_resolved');
SELECT pg_temp.scales_linearly('recipes_pos_resolved', 'SELECT * FROM recipes_pos_resolved');
SELECT pg_temp.scales_linearly('recipes_missing_product_counts', 'SELECT * FROM recipes_missing_product_counts');
SELECT pg_temp.scales_linearly('products_current_substitutions', 'SELECT * FROM products_current_substitutions');
SELECT pg_temp.scales_linearly('products_volatile_status', 'SELECT * FROM products_volatile_status');

SELECT * FROM pg_temp.scaling_results();

SELECT * FROM finish();

ROLLBACK;
