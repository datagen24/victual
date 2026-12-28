-- Before the cut-over at 0322: baseline, 0301.
CREATE OR REPLACE VIEW products_resolved AS
SELECT
	CASE
		WHEN p.parent_product_id IS NULL THEN
			p.id
		ELSE
			p.parent_product_id
	END AS parent_product_id,
	p.id AS sub_product_id
FROM products p
WHERE p.active = 1;
