-- Before the cut-over at 0322: baseline.
--
-- ---------------------------------------------------------------------------------------
-- prevent_infinite_nested_recipes_INS / prevent_infinite_nested_recipes_UPD
-- ---------------------------------------------------------------------------------------
-- CREATE TRIGGER prevent_infinite_nested_recipes_INS BEFORE INSERT ON recipes_nestings
-- BEGIN
--     SELECT CASE WHEN((
--         SELECT 1
--         FROM recipes_nestings_resolved rnr
--         WHERE NEW.recipe_id = rnr.includes_recipe_id
--             AND NEW.includes_recipe_id = rnr.recipe_id
--     ) NOTNULL) THEN RAISE(ABORT, 'Recursive nested recipe detected') END;
-- END;
--
-- CREATE TRIGGER prevent_infinite_nested_recipes_UPD BEFORE UPDATE ON recipes_nestings
-- BEGIN
--     SELECT CASE WHEN((
--         SELECT 1
--         FROM recipes_nestings_resolved rnr
--         WHERE NEW.recipe_id = rnr.includes_recipe_id
--             AND NEW.includes_recipe_id = rnr.recipe_id
--     ) NOTNULL) THEN RAISE(ABORT, 'Recursive nested recipe detected') END;
-- END;
CREATE OR REPLACE FUNCTION trg_prevent_infinite_nested_recipes_ins() RETURNS TRIGGER AS $$
BEGIN
	IF EXISTS (
		SELECT 1
		FROM recipes_nestings_resolved rnr
		WHERE NEW.recipe_id = rnr.includes_recipe_id
			AND NEW.includes_recipe_id = rnr.recipe_id
	) THEN
		RAISE EXCEPTION 'Recursive nested recipe detected';
	END IF;

	RETURN NEW;
END;
$$ LANGUAGE plpgsql;
