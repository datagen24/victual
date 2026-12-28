-- Before the cut-over at 0322: 0304, 0309.
--
-- Issue #866: stock_lineage_backfill as 0304 defined it, except that `lot_of` holds one lot per
-- (product, root) and ins_bookings joins it. The correlated subquery it replaces scanned `lots`
-- once per booking. Only family class E reads a non-addition booking's lot, and an E family has
-- exactly one live addition, so one row per (product, root) is the subquery's one row; the
-- subquery would have raised on a second.
CREATE OR REPLACE FUNCTION stock_lineage_backfill(p_product INTEGER DEFAULT NULL)
RETURNS TABLE (family_class TEXT, families BIGINT, stock_rows BIGINT)
LANGUAGE plpgsql AS $$
DECLARE
	v_bad TEXT;
BEGIN
	SELECT 'stock row ' || s.id INTO v_bad FROM stock s
	WHERE (p_product IS NULL OR s.product_id = p_product) AND s.amount IN ('NaN', 'Infinity', '-Infinity') LIMIT 1;
	IF v_bad IS NULL THEN
		SELECT 'booking ' || l.id INTO v_bad FROM stock_log l
		WHERE (p_product IS NULL OR l.product_id = p_product) AND l.amount IN ('NaN', 'Infinity', '-Infinity') LIMIT 1;
	END IF;
	IF v_bad IS NOT NULL THEN
		RAISE EXCEPTION 'ADR-0036 backfill: % has a non-finite amount and cannot be attributed', v_bad;
	END IF;

	RETURN QUERY
	WITH fam AS MATERIALIZED (
		SELECT * FROM stock_lineage_families(p_product)
	), lots AS MATERIALIZED (
		SELECT DISTINCT f.product_id, f.root, f.class, l.id AS lot_id, l.amount AS lot_amount
		FROM fam f JOIN stock_log l ON l.stock_id = f.stock_id AND l.product_id = f.product_id
		WHERE f.class IN ('E', 'X') AND l.undone = 0 AND stock_log_is_addition(l.transaction_type, l.amount)
	), lot_of AS (
		SELECT lo.product_id, lo.root, min(lo.lot_id) AS lot_id FROM lots lo GROUP BY lo.product_id, lo.root
	), ins_rows AS (
		INSERT INTO stock_row_lots (stock_row_id, lot_id, amount, basis)
		SELECT s.id, lo.lot_id, CASE WHEN f.class = 'E' THEN s.amount ELSE lo.lot_amount END, 'derived'
		FROM stock s
		JOIN fam f ON f.stock_id = s.stock_id AND f.product_id = s.product_id
		JOIN lots lo ON lo.product_id = f.product_id AND lo.root = f.root
		WHERE s.amount > 0
		RETURNING 1
	), ins_pool AS (
		INSERT INTO stock_row_lots (stock_row_id, lot_id, amount, basis)
		SELECT s.id, NULL, s.amount, 'unknown'
		FROM stock s JOIN fam f ON f.stock_id = s.stock_id AND f.product_id = s.product_id
		WHERE f.class = 'U' AND s.amount > 0
		RETURNING 1
	), ins_bookings AS (
		INSERT INTO stock_booking_lots (booking_id, lot_id, amount, basis)
		SELECT l.id,
			CASE WHEN stock_log_is_addition(l.transaction_type, l.amount) THEN l.id ELSE o.lot_id END,
			l.amount,
			CASE WHEN f.class IN ('E', 'X') THEN 'derived' ELSE 'unknown' END
		FROM stock_log l JOIN fam f ON f.stock_id = l.stock_id AND f.product_id = l.product_id
		LEFT JOIN lot_of o ON o.product_id = f.product_id AND o.root = f.root
		WHERE l.amount <> 0 AND f.class <> 'N'
			AND (f.class = 'E' OR stock_log_is_addition(l.transaction_type, l.amount))
		RETURNING 1
	), counts AS (
		SELECT (SELECT count(*) FROM ins_rows) + (SELECT count(*) FROM ins_pool) + (SELECT count(*) FROM ins_bookings) AS n
	)
	SELECT f.class, count(DISTINCT (f.product_id, f.root)),
		(SELECT count(*) FROM stock s JOIN fam g ON g.stock_id = s.stock_id AND g.product_id = s.product_id WHERE g.class = f.class)
	FROM fam f CROSS JOIN counts
	GROUP BY f.class, counts.n;
END
$$;
