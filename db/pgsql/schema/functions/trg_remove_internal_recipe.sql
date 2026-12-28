-- Before the cut-over at 0322: baseline.
--
-- CREATE TRIGGER remove_internal_recipe AFTER DELETE ON meal_plan
-- BEGIN
-- 	/* This contains practically the same logic as the trigger create_internal_recipe */
-- 	... (day/week recipe rebuild identical to create_internal_recipe, using OLD instead of NEW) ...
--
-- 	-- Remove shadow recipes per meal plan recipe
-- 	DELETE FROM recipes
-- 	WHERE type = 'mealplan-shadow'
-- 		AND name NOT IN (SELECT CAST(day AS TEXT) || '#' || CAST(id AS TEXT) FROM meal_plan WHERE type = 'recipe');
-- END;
--
-- No shadow-recipe (re)creation here (the row is gone), just rebuilding the day/week
-- recipes from what remains and sweeping out any shadow recipe that no longer corresponds
-- to a live meal_plan 'recipe' row.
CREATE OR REPLACE FUNCTION trg_remove_internal_recipe() RETURNS TRIGGER AS $$
BEGIN
	-- Create a recipe per day
	DELETE FROM recipes
	WHERE name = CAST(OLD.day AS TEXT)
		AND type = 'mealplan-day';

	INSERT INTO recipes
		(id, name, type)
	VALUES
		(victual_next_internal_recipe_id(), CAST(OLD.day AS TEXT), 'mealplan-day');

	-- Create a recipe per week
	DELETE FROM recipes
	WHERE name = victual_mealplan_week_name(OLD.day)
		AND type = 'mealplan-week';

	INSERT INTO recipes
		(id, name, type)
	VALUES
		(victual_next_internal_recipe_id(), victual_mealplan_week_name(OLD.day), 'mealplan-week');

	-- Delete all current nestings entries for the day and week recipe
	DELETE FROM recipes_nestings
	WHERE recipe_id IN (SELECT id FROM recipes WHERE name = CAST(OLD.day AS TEXT) AND type = 'mealplan-day')
		OR recipe_id IN (SELECT id FROM recipes WHERE name = victual_mealplan_week_name(OLD.day) AND type = 'mealplan-week');

	-- Add all recipes for this day as included recipes in the day-recipe
	INSERT INTO recipes_nestings
		(recipe_id, includes_recipe_id, servings)
	SELECT (SELECT id FROM recipes WHERE name = CAST(OLD.day AS TEXT) AND type = 'mealplan-day'), recipe_id, SUM(recipe_servings)
	FROM meal_plan
	WHERE day = OLD.day
		AND type = 'recipe'
		AND recipe_id IS NOT NULL
	GROUP BY recipe_id;

	-- Add all recipes for this week as included recipes in the week-recipe
	INSERT INTO recipes_nestings
		(recipe_id, includes_recipe_id, servings)
	SELECT (SELECT id FROM recipes WHERE name = victual_mealplan_week_name(OLD.day) AND type = 'mealplan-week'), recipe_id, SUM(recipe_servings)
	FROM meal_plan
	WHERE victual_mealplan_week_name(day) = victual_mealplan_week_name(OLD.day)
		AND type = 'recipe'
		AND recipe_id IS NOT NULL
	GROUP BY recipe_id;

	-- Add all products for this day as ingredients in the day-recipe
	INSERT INTO recipes_pos
		(recipe_id, product_id, amount, qu_id)
	SELECT (SELECT id FROM recipes WHERE name = CAST(OLD.day AS TEXT) AND type = 'mealplan-day'), product_id, SUM(product_amount), product_qu_id
	FROM meal_plan
	WHERE day = OLD.day
		AND type = 'product'
		AND product_id IS NOT NULL
	GROUP BY product_id, product_qu_id;

	-- Add all products for this week as ingredients in the week-recipe
	INSERT INTO recipes_pos
		(recipe_id, product_id, amount, qu_id)
	SELECT (SELECT id FROM recipes WHERE name = victual_mealplan_week_name(OLD.day) AND type = 'mealplan-week'), product_id, SUM(product_amount), product_qu_id
	FROM meal_plan
	WHERE victual_mealplan_week_name(day) = victual_mealplan_week_name(OLD.day)
		AND type = 'product'
		AND product_id IS NOT NULL
	GROUP BY product_id, product_qu_id;

	-- Remove shadow recipes per meal plan recipe
	DELETE FROM recipes
	WHERE type = 'mealplan-shadow'
		AND name NOT IN (SELECT CAST(day AS TEXT) || '#' || CAST(id AS TEXT) FROM meal_plan WHERE type = 'recipe');

	RETURN NULL;
END;
$$ LANGUAGE plpgsql;
