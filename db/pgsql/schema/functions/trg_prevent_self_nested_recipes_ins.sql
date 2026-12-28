-- Before the cut-over at 0322: baseline.
--
-- ---------------------------------------------------------------------------------------
-- prevent_self_nested_recipes_INS / prevent_self_nested_recipes_UPD
-- ---------------------------------------------------------------------------------------
-- CREATE TRIGGER prevent_self_nested_recipes_INS BEFORE INSERT ON recipes_nestings
-- BEGIN
-- SELECT CASE WHEN((
-- 	SELECT 1
-- 	FROM recipes_nestings
-- 	WHERE NEW.recipe_id = NEW.includes_recipe_id
-- 	)
-- 	NOTNULL) THEN RAISE(ABORT, 'Recursive nested recipe detected') END;
-- END;
--
-- CREATE TRIGGER prevent_self_nested_recipes_UPD BEFORE UPDATE ON recipes_nestings
-- BEGIN
-- SELECT CASE WHEN((
-- 	SELECT 1
-- 	FROM recipes_nestings
-- 	WHERE NEW.recipe_id = NEW.includes_recipe_id
-- 	)
-- 	NOTNULL) THEN RAISE(ABORT, 'Recursive nested recipe detected') END;
-- END;
--
-- Ported literally, including the fact that the inner SELECT queries recipes_nestings but
-- never actually filters by it (WHERE NEW.recipe_id = NEW.includes_recipe_id references only
-- NEW, not the table) - it is really just "IF NEW.recipe_id = NEW.includes_recipe_id", made
-- true or false once per row in recipes_nestings only to obtain a non-null/null result the
-- surrounding CASE can test. Preserved as-is; not "simplified" per the porting rules.
CREATE OR REPLACE FUNCTION trg_prevent_self_nested_recipes_ins() RETURNS TRIGGER AS $$
BEGIN
	IF EXISTS (
		SELECT 1
		FROM recipes_nestings
		WHERE NEW.recipe_id = NEW.includes_recipe_id
	) THEN
		RAISE EXCEPTION 'Recursive nested recipe detected';
	END IF;

	RETURN NEW;
END;
$$ LANGUAGE plpgsql;
