-- Before the cut-over at 0322: baseline, 0275, 0301, 0315.
--
-- migrations/0275.pgsql.sql's view with its columns written out and legacy_zero_price
-- appended. Not s.*: that would also re-expand over stock.import_epoch, which migration 0283
-- added after 0275 last froze the list, and put it on every stock-entries response.
CREATE OR REPLACE VIEW stock_next_use AS
SELECT
	(CAST(ROW_NUMBER() OVER(PARTITION BY s.product_id ORDER BY CASE WHEN COALESCE(p.default_consume_location_id, -1) = s.location_id THEN 0 ELSE 1 END ASC, s.open DESC, s.best_before_date ASC, s.purchased_date ASC) AS INTEGER)) * -1 AS priority,
	s.id, s.product_id, s.amount, s.best_before_date, s.purchased_date, s.stock_id, s.price, s.open,
	s.opened_date, s.row_created_timestamp, s.location_id, s.shopping_location_id, s.note,
	s.opened_amount, s.opened_qu_id, s.opened_tare, s.opened_measured_at,
	s.legacy_zero_price
FROM stock s
JOIN products p
	ON p.id = s.product_id
ORDER BY CASE WHEN COALESCE(p.default_consume_location_id, -1) = s.location_id THEN 0 ELSE 1 END ASC, s.open DESC, s.best_before_date ASC, s.purchased_date ASC;
