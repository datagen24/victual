-- Before the cut-over at 0322: 0276, 0301.
--
-- The shortfall report, in the shape migrations/0268.pgsql.sql's product_groups_missing
-- took: a derived table computing amount_missing per (product, location) pair, filtered down
-- to the rows actually short. Unlike the group view there is exactly one "member" per row -
-- the pair names both the product and the location directly - so there is no double-counting
-- trap to guard against; what this view still has to get right is the same opened-stock
-- discount, applied per product via treat_opened_as_out_of_stock, and excluding an inactive
-- product or an inactive location the same way an inactive group is excluded: in the join,
-- not as a bare outer WHERE, so that a location or product that was deactivated after the
-- minimum was set disappears from the shortfall list instead of reporting a stale amount.
--
-- Read from `stock` directly rather than from `stock_current_locations`: that view already
-- sums by (product_id, location_id), which is the right grouping, but it has no opened-stock
-- discount and is not worth adding one to for a single caller.
-- quick_refill_amount and default_refill_location_id_from ride along so the stock overview
-- can render the one-tap refill button straight from this one call, rather than joining
-- /objects/products per row it lists - the refill destination is this row's own location_id,
-- not the product's default_refill_location_id_to, per the plan's "surfaced where the
-- shortfall is reported" (public/viewjs/stockoverview.js renders no button when either is
-- unset, since there is nothing to preset the action with).
CREATE OR REPLACE VIEW product_location_missing AS
SELECT *
FROM (
	SELECT
		pl.id,
		pl.product_id,
		p.name AS product_name,
		pl.location_id,
		l.name AS location_name,
		pl.min_stock_amount,
		pl.min_stock_amount - COALESCE(loc.effective_amount, 0) AS amount_missing,
		p.quick_refill_amount,
		p.default_refill_location_id_from
	FROM product_location_min_stock pl
	JOIN products p
		ON p.id = pl.product_id
	JOIN locations l
		ON l.id = pl.location_id
	LEFT JOIN (
		SELECT
			s.product_id,
			s.location_id,
			COALESCE(SUM(s.amount), 0)
				- CASE WHEN p2.treat_opened_as_out_of_stock = 1
					THEN COALESCE(SUM(CASE WHEN s.open = 1 THEN s.amount ELSE 0 END), 0)
					ELSE 0 END AS effective_amount
		FROM stock s
		JOIN products p2
			ON p2.id = s.product_id
		GROUP BY s.product_id, s.location_id, p2.treat_opened_as_out_of_stock
	) loc
		ON loc.product_id = pl.product_id
		AND loc.location_id = pl.location_id
	WHERE pl.min_stock_amount != 0
		AND COALESCE(p.active, 0) = 1
		AND COALESCE(l.active, 0) = 1
) x
WHERE x.amount_missing > 0;
