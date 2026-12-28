-- Before the cut-over at 0322: baseline, 0301.
-- @depends: stock_current, stock_missing_products, victual_user_setting
--
-- NOTE for reviewers: JULIANDAY(a) - JULIANDAY('now', 'localtime') is translated per the
-- porting rules as EXTRACT(EPOCH FROM (a::timestamp - date_trunc('second', LOCALTIMESTAMP)))
-- / 86400.0. The result is only ever used inside CASE WHEN conditions here, never projected
-- as a value, so the NUMERIC type EXTRACT(EPOCH ...) produces (Hazard 13) never reaches the
-- output - current_due_status is a plain text result.
CREATE OR REPLACE VIEW products_volatile_status AS
SELECT
	-1 AS id, -- Dummy
	p.id AS product_id,
	p.name AS product_name,
	CASE WHEN (EXTRACT(EPOCH FROM (sc.best_before_date::timestamp - date_trunc('second', LOCALTIMESTAMP))) / 86400.0) < 0 THEN
		CASE WHEN p.due_type = 1 THEN 'overdue' ELSE 'expired' END
	ELSE
		CASE WHEN (EXTRACT(EPOCH FROM (sc.best_before_date::timestamp - date_trunc('second', LOCALTIMESTAMP))) / 86400.0) < CAST(victual_user_setting('stock_due_soon_days') AS INT) THEN
			'due_soon'
		ELSE
			'ok'
		END
	END AS current_due_status,
	CASE WHEN smp.id IS NOT NULL THEN 1 ELSE 0 END AS is_currently_below_min_stock_amount
FROM products p
LEFT JOIN stock_current sc
	ON p.id = sc.product_id
LEFT JOIN stock_missing_products smp
	ON p.id = smp.id;
