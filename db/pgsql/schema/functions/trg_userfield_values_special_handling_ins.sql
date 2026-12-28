-- Before the cut-over at 0322: baseline.
--
-- ---------------------------------------------------------------------------------------
-- userfield_values_special_handling_INS
-- ---------------------------------------------------------------------------------------
-- CREATE TRIGGER userfield_values_special_handling_INS AFTER INSERT ON userfield_values
-- BEGIN
-- 	-- Entity stock:
-- 	-- object_id is the transaction_id on insert -> replace it by the corresponding stock_id
-- 	INSERT OR REPLACE INTO userfield_values
-- 		(field_id, object_id, value)
-- 	SELECT uv.field_id, sl.stock_id, uv.value
-- 	FROM userfield_values uv
-- 	JOIN stock_log sl
-- 		ON uv.object_id = sl.transaction_id
-- 		AND sl.transaction_type IN ('purchase', 'inventory-correction', 'stock-edit-new')
-- 	WHERE uv.field_id IN (SELECT id FROM userfields WHERE entity = 'stock')
-- 		AND uv.field_id = NEW.field_id
-- 		AND uv.object_id = NEW.object_id;
--
-- 	DELETE FROM userfield_values
-- 	WHERE field_id IN (SELECT id FROM userfields WHERE entity = 'stock')
-- 		AND field_id = NEW.field_id
-- 		AND object_id = NEW.object_id;
-- END;
--
-- Genuinely cross-table (userfield_values <-> stock_log) and re-targets a *different* row
-- (a new one keyed by stock_id) rather than fixing up the row it just inserted, so this
-- stays a real AFTER trigger. "INSERT OR REPLACE" -> INSERT ... ON CONFLICT (field_id,
-- object_id) DO UPDATE, using the table's own UNIQUE(field_id, object_id) constraint as the
-- conflict target, since userfield_values has no separate primary-key-only replace path
-- that would differ in effect here.
--
-- See prevent_empty_userfields_INS above for why this trigger must run *after* it
-- (alphabetical order already gives the correct sequence, no renaming needed).
CREATE OR REPLACE FUNCTION trg_userfield_values_special_handling_ins() RETURNS TRIGGER AS $$
BEGIN
	-- Recursion guard - see the file header's "Recursion note". Without this, the INSERT
	-- below would re-fire this same trigger on the row it just inserted, and that nested
	-- invocation's unconditional DELETE would immediately remove the row again.
	IF pg_trigger_depth() > 1 THEN
		RETURN NULL;
	END IF;

	-- Entity stock:
	-- object_id is the transaction_id on insert -> replace it by the corresponding stock_id
	INSERT INTO userfield_values
		(field_id, object_id, value)
	SELECT uv.field_id, sl.stock_id, uv.value
	FROM userfield_values uv
	JOIN stock_log sl
		ON uv.object_id = sl.transaction_id
		AND sl.transaction_type IN ('purchase', 'inventory-correction', 'stock-edit-new')
	WHERE uv.field_id IN (SELECT id FROM userfields WHERE entity = 'stock')
		AND uv.field_id = NEW.field_id
		AND uv.object_id = NEW.object_id
	ON CONFLICT (field_id, object_id) DO UPDATE SET value = EXCLUDED.value;

	DELETE FROM userfield_values
	WHERE field_id IN (SELECT id FROM userfields WHERE entity = 'stock')
		AND field_id = NEW.field_id
		AND object_id = NEW.object_id;

	RETURN NULL;
END;
$$ LANGUAGE plpgsql;
