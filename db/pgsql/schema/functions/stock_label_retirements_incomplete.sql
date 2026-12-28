-- Before the cut-over at 0322: 0303.
--
-- R1: the number of retired stock-entry labels without exactly one event. Zero after the
-- backfill; the migration fails otherwise.
CREATE OR REPLACE FUNCTION stock_label_retirements_incomplete() RETURNS BIGINT LANGUAGE sql STABLE AS $$
	SELECT count(*)
	FROM labels l
	WHERE l.kind = 'stock_entry' AND l.retired_at IS NOT NULL
		AND (SELECT count(*) FROM stock_label_retirements e WHERE e.label_uid = l.uid) <> 1
$$;
