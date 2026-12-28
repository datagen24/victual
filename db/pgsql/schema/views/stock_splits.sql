-- Before the cut-over at 0322: baseline, 0275, 0290, 0301, 0315.
--
-- migrations/0290.pgsql.sql's stock_splits with the marker in the grouping key.
CREATE OR REPLACE VIEW stock_splits AS

/*
	Helper view which shows splitted stock rows which could be compacted

	Stock entries with a stock_id starting with "x", those with userfields, those carrying a
	measured remainder (opened_amount IS NOT NULL), those with a real (non-sentinel) due date,
	and those carrying a live stock_entry label shouldn't be compacted. A price of 0 read as
	unknown (legacy_zero_price) is never merged with a known 0.
*/

SELECT
	s.product_id,
	SUM(s.amount) AS total_amount,
	MIN(s.stock_id) AS stock_id_to_keep,
	MAX(s.id) AS id_to_keep,
	string_agg(s.id::text, ',') AS id_group,
	string_agg(s.stock_id::text, ',') AS stock_id_group,
	MIN(s.id) AS id -- Dummy
FROM stock s
WHERE s.stock_id NOT LIKE 'x%'
	AND s.opened_amount IS NULL
	AND (s.best_before_date IS NULL OR s.best_before_date = '2999-12-31')
	AND NOT EXISTS(
		SELECT 1 FROM userfield_values
		WHERE object_id = s.stock_id
			AND field_id IN (SELECT id FROM userfields WHERE entity = 'stock')
			AND COALESCE(value, '') != ''
		)
	AND NOT EXISTS(
		SELECT 1 FROM labels
		WHERE kind = 'stock_entry'
			AND target_id = s.id
			AND retired_at IS NULL
		)
GROUP BY s.product_id, s.best_before_date, s.purchased_date, s.price, s.legacy_zero_price, s.open, s.opened_date, s.location_id, s.shopping_location_id, COALESCE(s.note, '')
HAVING COUNT(*) > 1;
