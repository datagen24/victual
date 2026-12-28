-- Before the cut-over at 0322: baseline, 0301.
-- @depends: users_dto
--
-- NOTE for reviewers: u.display_name, p.name, qu.name and qu.name_plural are added to
-- GROUP BY (absent upstream) to satisfy PostgreSQL's stricter GROUP BY rules (Hazard 6).
-- This does not change the result set: each is functionally dependent on an already-grouped
-- column (display_name on user_id via the users_dto join key; name/name_plural on
-- product_id, since qu.id is derived from p.qu_id_stock which is itself a property of the
-- grouped product), so each group still has exactly one value for each added column.
CREATE OR REPLACE VIEW uihelper_stock_journal_summary AS
SELECT
	user_id AS id, -- Dummy, LessQL needs an id column
	user_id, u.display_name AS user_display_name,
	p.name AS product_name,
	product_id,
	transaction_type,
	qu.name AS qu_name,
	qu.name_plural AS qu_name_plural,
	SUM(amount) AS amount
FROM stock_log sl
JOIN users_dto u
	ON sl.user_id = u.id
JOIN products p
	ON sl.product_id = p.id
JOIN quantity_units qu
	ON p.qu_id_stock = qu.id
WHERE undone = 0
GROUP BY user_id, product_id, transaction_type, u.display_name, p.name, qu.name, qu.name_plural;
