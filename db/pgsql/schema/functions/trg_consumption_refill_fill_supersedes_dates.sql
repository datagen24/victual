-- Before the cut-over at 0322: 0307.
--
-- A newer fill permanently ends the explicit date entered for an older one. "Newer" is the order
-- that decides the current fill: filled_on, then id. A fill recorded with an earlier date than the
-- fill an explicit date belongs to is not newer, and leaves that date alone.
CREATE OR REPLACE FUNCTION trg_consumption_refill_fill_supersedes_dates() RETURNS TRIGGER AS $$
BEGIN
	UPDATE consumption_refill_dates d
	SET ended_at = now(), ended_reason = 'superseded'
	FROM consumption_refill_fills older
	WHERE d.recipe_id = NEW.recipe_id
		AND d.ended_at IS NULL
		AND older.id = d.fill_id
		AND (older.filled_on, older.id) < (NEW.filled_on, NEW.id);
	RETURN NULL;
END;
$$ LANGUAGE plpgsql;
