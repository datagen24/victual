-- Before the cut-over at 0322: baseline, 0301.
CREATE OR REPLACE VIEW product_barcodes_comma_separated AS
SELECT
	MIN(pb.id) AS id, -- Dummy, LessQL needs an id column. Not in GROUP BY upstream
	-- (SQLite tolerates bare non-grouped columns); PostgreSQL requires an aggregate, and
	-- MIN() is used rather than adding pb.id to GROUP BY because that would produce one
	-- row per barcode instead of one row per product_id, defeating the view's purpose.
	pb.product_id,
	string_agg(pb.barcode, ',') AS barcodes
FROM product_barcodes pb
JOIN products p
	ON pb.product_id = p.id
WHERE p.active = 1
GROUP BY pb.product_id;
