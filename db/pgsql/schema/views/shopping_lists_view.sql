-- Before the cut-over at 0322: baseline, 0301.
--
-- NOTE for reviewers: COUNT(*) is PostgreSQL BIGINT, not INTEGER like in SQLite. Cast back
-- to INTEGER so item_count keeps serialising as a plain JSON integer.
CREATE OR REPLACE VIEW shopping_lists_view AS
SELECT
	id,
	name,
	description,
	row_created_timestamp,
	CAST(COALESCE((SELECT COUNT(*) FROM shopping_list WHERE shopping_list_id = sl.id), 0) AS INTEGER) AS item_count
FROM shopping_lists sl;
