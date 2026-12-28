-- Before the cut-over at 0322: baseline.
--
-- ---------------------------------------------------------------------------------------
-- recipes_pos_qu_id_default
-- ---------------------------------------------------------------------------------------
-- CREATE TRIGGER recipes_pos_qu_id_default AFTER INSERT ON recipes_pos
-- BEGIN
-- 	UPDATE recipes_pos
-- 	SET qu_id = (SELECT qu_id_stock FROM products where id = product_id)
-- 	WHERE id = NEW.id
-- 		AND IFNULL(qu_id, '') = '';
--
-- 	SELECT CASE WHEN((
-- 		SELECT 1
-- 		FROM recipes_pos rp
-- 		JOIN quantity_unit_conversions_resolved qucr
-- 			ON qucr.product_id = rp.product_id
-- 			AND qucr.to_qu_id = rp.qu_id
-- 		WHERE rp.id = NEW.id
--
-- 		UNION
--
-- 		-- only_check_single_unit_in_stock = 1 ingredients can have any QU
-- 		SELECT 1
-- 		FROM recipes_pos rp
-- 		WHERE rp.id = NEW.id
-- 			AND IFNULL(rp.only_check_single_unit_in_stock, 0) = 1
-- 	) ISNULL) THEN RAISE(ABORT, 'Provided qu_id doesn''t have a related conversion for that product') END;
-- END;
--
-- NON-OBVIOUS DECISION for reviewer: this is an AFTER INSERT trigger with two parts - a
-- self-row fixup (default qu_id from the product's stock unit) followed by a validation
-- that reads the row back via a self-join on rp.id = NEW.id. Per the README, the fixup part
-- alone would become a BEFORE INSERT assigning NEW.qu_id. The validation, however, cannot
-- simply move to a BEFORE trigger unchanged: rp.id = NEW.id only finds a row because the
-- AFTER trigger runs once the row already exists in the table. In a BEFORE trigger the row
-- has not been inserted yet, so that self-join would always see zero rows.
-- Rewritten to validate directly against NEW.product_id / NEW.qu_id / NEW.only_check_single_unit_in_stock
-- (using NEW.qu_id only after it has been defaulted above, in the same function, so it holds
-- the same value the original trigger's self-join would have read back) instead of
-- rereading the row from the table. This is logically identical to the original - the
-- self-join added nothing beyond looking at the very row that was just written - and lets
-- the whole trigger become a single BEFORE INSERT, avoiding the AFTER-trigger self-update.
CREATE OR REPLACE FUNCTION trg_recipes_pos_qu_id_default() RETURNS TRIGGER AS $$
BEGIN
	IF NEW.qu_id IS NULL THEN
		NEW.qu_id := (SELECT qu_id_stock FROM products WHERE id = NEW.product_id);
	END IF;

	IF NOT EXISTS (
		SELECT 1
		FROM quantity_unit_conversions_resolved qucr
		WHERE qucr.product_id = NEW.product_id
			AND qucr.to_qu_id = NEW.qu_id
	) AND COALESCE(NEW.only_check_single_unit_in_stock, 0) <> 1 THEN
		RAISE EXCEPTION 'Provided qu_id doesn''t have a related conversion for that product';
	END IF;

	RETURN NEW;
END;
$$ LANGUAGE plpgsql;
