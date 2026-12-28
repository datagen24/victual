-- Before the cut-over at 0322: baseline, 0267, 0301, 0302.
CREATE OR REPLACE VIEW stock_edited_entries AS
/*
	Returns stock_id's whose origin booking has been corrected by a manual edit.

	The edit need not be on the stock_id that carries the origin booking: an entry split
	off by a partial open has a stock_id of its own and no booking of its own, and
	stock_entry_origins is what ties it back. One row per stock_id in the group, all
	carrying the group's answer, because that is the shape the three consumers want -- they
	exclude origin rows by "stock_id IN this view", pick the surviving booking by
	"id IN stock_log_id_of_newest_edited_entry", and read the amount through a join on
	stock_id.
*/
WITH bookings AS (
	SELECT
		sl.id,
		sl.stock_id,
		sl.amount,
		sl.transaction_type,
		sl.undone,
		NULL::DOUBLE PRECISION AS correction
	FROM stock_log sl
	WHERE NOT (sl.transaction_type = 'stock-edit-new' AND sl.undone = 0)
	UNION ALL
	-- What each live edit removed from its entry, as a signed amount: negative when the
	-- edit reduced the entry, positive when it raised it.
	SELECT
		sl.id,
		sl.stock_id,
		sl.amount,
		sl.transaction_type,
		sl.undone,
		sl.amount - COALESCE(sl_old.amount, sl.amount)
	FROM stock_log sl
	LEFT JOIN LATERAL (
		-- The correlated partner where there is one; the nearest preceding
		-- "stock-edit-old" on the same entry otherwise. EditStockEntry() writes the pair
		-- adjacently inside one transaction, so the two agree except where concurrent
		-- edits of one entry interleaved their ids -- which is where the correlation id
		-- is the only thing that can tell them apart.
		SELECT sl_prev.amount
		FROM stock_log sl_prev
		WHERE sl_prev.transaction_type = 'stock-edit-old'
			AND sl_prev.stock_id = sl.stock_id
			AND sl_prev.id < sl.id
		ORDER BY (sl_prev.correlation_id IS NOT DISTINCT FROM sl.correlation_id) DESC, sl_prev.id DESC
		LIMIT 1
	) sl_old ON TRUE
	WHERE sl.transaction_type = 'stock-edit-new'
		AND sl.undone = 0
),
keyed AS (
	SELECT
		b.stock_id,
		-- What the group started with. SUM rather than a single row: CompactStockEntries()
		-- merges entries that are equal in every attribute, rewriting their stock_ids to
		-- one, so a stock_id can carry more than one purchase.
		SUM(b.amount) FILTER (
			WHERE b.undone = 0
				AND b.transaction_type IN ('purchase', 'inventory-correction', 'self-production')
				AND b.amount > 0
		) OVER origin_group AS origin_amount,
		MAX(b.id) FILTER (WHERE b.transaction_type = 'stock-edit-new' AND b.undone = 0) OVER origin_group AS stock_log_id_of_newest_edited_entry,
		SUM(b.correction) OVER origin_group AS correction
	FROM bookings b
	LEFT JOIN stock_entry_origins seo
		ON seo.stock_id = b.stock_id
	WINDOW origin_group AS (PARTITION BY COALESCE(seo.origin_stock_id, b.stock_id) COLLATE "C")
)
SELECT DISTINCT
	k.stock_id,
	k.stock_log_id_of_newest_edited_entry,
	k.origin_amount + k.correction AS edited_origin_amount
FROM keyed k
WHERE k.origin_amount IS NOT NULL
	AND k.stock_log_id_of_newest_edited_entry IS NOT NULL;
