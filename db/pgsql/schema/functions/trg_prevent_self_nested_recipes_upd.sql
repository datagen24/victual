-- Before the cut-over at 0322: baseline.
CREATE OR REPLACE FUNCTION trg_prevent_self_nested_recipes_upd() RETURNS TRIGGER AS $$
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
