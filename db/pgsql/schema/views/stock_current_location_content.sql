-- Before the cut-over at 0322: baseline, 0301.
--
-- NOTE for reviewers: two deliberate deviations from a literal translation here, both
-- required for correctness/loadability rather than being "improvements":
--   1. ROUND(double precision, integer) does not exist in PostgreSQL - only
--      round(double precision) [1-arg] and round(numeric, integer) [2-arg] do. The value
--      is cast to numeric to call the 2-arg form and cast back to double precision
--      afterwards so a NUMERIC (which serialises as a JSON string) never leaks out.
--   2. The correlated subquery for amount_opened originally correlates on the bare
--      `s.location_id` column, which is not itself a GROUP BY key (the GROUP BY key is
--      `IFNULL(s.location_id, p.location_id)`). SQLite tolerates this and picks an
--      arbitrary group member's s.location_id; PostgreSQL's stricter GROUP BY rules reject
--      it outright ("column ... must appear in GROUP BY clause or be used in an aggregate
--      function", and this applies even when the expression is repeated verbatim inside
--      the correlated subquery). To fix this, the COALESCE is computed once in a derived
--      table (sp) so that GROUP BY/correlation is against a real, single-valued column
--      rather than an expression over two ungrouped base-table columns. This correlates on
--      the same location this row is reporting on, matching the apparent original intent.
CREATE OR REPLACE VIEW stock_current_location_content AS
SELECT
	sp.location_id,
	sp.product_id,
	SUM(sp.amount) AS amount,
	CAST(ROUND(CAST(SUM(COALESCE(sp.price, 0) * sp.amount) AS numeric), 2) AS double precision) AS value,
	MIN(sp.best_before_date) AS best_before_date,
	COALESCE((SELECT SUM(amount) FROM stock WHERE product_id = sp.product_id AND location_id = sp.location_id AND open = 1), 0) AS amount_opened
FROM (
	SELECT
		COALESCE(s.location_id, p.location_id) AS location_id,
		s.product_id,
		s.amount,
		s.price,
		s.best_before_date
	FROM stock s
	JOIN products p
		ON s.product_id = p.id
		AND p.active = 1
) sp
GROUP BY sp.location_id, sp.product_id;
