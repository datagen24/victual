-- Before the cut-over at 0322: baseline.
CREATE OR REPLACE FUNCTION trg_prevent_infinite_nested_recipes_upd() RETURNS TRIGGER AS $$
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
