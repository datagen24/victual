-- Before the cut-over at 0322: baseline.
--
-- ---------------------------------------------------------------------------------------
-- create_internal_recipe / update_internal_recipe / remove_internal_recipe
-- ---------------------------------------------------------------------------------------
-- These three triggers on meal_plan (AFTER INSERT / AFTER UPDATE / AFTER DELETE) all
-- maintain the same "internal recipes" bookkeeping: one shadow recipe of type
-- 'mealplan-day' per day, one of type 'mealplan-week' per (year, week), and (for
-- create/update only) one of type 'mealplan-shadow' per individual meal_plan row of
-- type 'recipe'. See hazard 9 in db/pgsql/README.md and the victual_mealplan_week_name()
-- helper above for how the week name is computed identically to how
-- meal_plan_internal_recipe_relation reads it back.
--
-- CREATE TRIGGER create_internal_recipe AFTER INSERT ON meal_plan
-- BEGIN
-- 	/* This contains practically the same logic as the trigger remove_internal_recipe */
--
-- 	-- Create a recipe per day
-- 	DELETE FROM recipes
-- 	WHERE name = NEW.day
-- 		AND type = 'mealplan-day';
--
-- 	INSERT OR REPLACE INTO recipes
-- 		(id, name, type)
-- 	VALUES
-- 		((SELECT MIN(id) - 1 FROM recipes), NEW.day, 'mealplan-day');
--
-- 	-- Create a recipe per week
-- 	DELETE FROM recipes
-- 	WHERE name = LTRIM(STRFTIME('%Y-%W', NEW.day), '0')
-- 		AND type = 'mealplan-week';
--
-- 	INSERT INTO recipes
-- 		(id, name, type)
-- 	VALUES
-- 		((SELECT MIN(id) - 1 FROM recipes), LTRIM(STRFTIME('%Y-%W', NEW.day), '0'), 'mealplan-week');
--
-- 	-- Delete all current nestings entries for the day and week recipe
-- 	DELETE FROM recipes_nestings
-- 	WHERE recipe_id IN (SELECT id FROM recipes WHERE name = NEW.day AND type = 'mealplan-day')
-- 		OR recipe_id IN (SELECT id FROM recipes WHERE name = LTRIM(STRFTIME('%Y-%W', NEW.day), '0') AND type = 'mealplan-week');
--
-- 	-- Add all recipes for this day as included recipes in the day-recipe
-- 	INSERT INTO recipes_nestings
-- 		(recipe_id, includes_recipe_id, servings)
-- 	SELECT (SELECT id FROM recipes WHERE name = NEW.day AND type = 'mealplan-day'), recipe_id, SUM(recipe_servings)
-- 	FROM meal_plan
-- 	WHERE day = NEW.day
-- 		AND type = 'recipe'
-- 		AND recipe_id IS NOT NULL
-- 	GROUP BY recipe_id;
--
-- 	-- Add all recipes for this week as included recipes in the week-recipe
-- 	INSERT INTO recipes_nestings
-- 		(recipe_id, includes_recipe_id, servings)
-- 	SELECT (SELECT id FROM recipes WHERE name = LTRIM(STRFTIME('%Y-%W', NEW.day), '0') AND type = 'mealplan-week'), recipe_id, SUM(recipe_servings)
-- 	FROM meal_plan
-- 	WHERE STRFTIME('%Y-%W', day) = STRFTIME('%Y-%W', NEW.day)
-- 		AND type = 'recipe'
-- 		AND recipe_id IS NOT NULL
-- 	GROUP BY recipe_id;
--
-- 	-- Add all products for this day as ingredients in the day-recipe
-- 	INSERT INTO recipes_pos
-- 		(recipe_id, product_id, amount, qu_id)
-- 	SELECT (SELECT id FROM recipes WHERE name = NEW.day AND type = 'mealplan-day'), product_id, SUM(product_amount), product_qu_id
-- 	FROM meal_plan
-- 	WHERE day = NEW.day
-- 		AND type = 'product'
-- 		AND product_id IS NOT NULL
-- 	GROUP BY product_id, product_qu_id;
--
-- 	-- Add all products for this week as ingredients in the week-recipe
-- 	INSERT INTO recipes_pos
-- 		(recipe_id, product_id, amount, qu_id)
-- 	SELECT (SELECT id FROM recipes WHERE name = LTRIM(STRFTIME('%Y-%W', NEW.day), '0') AND type = 'mealplan-week'), product_id, SUM(product_amount), product_qu_id
-- 	FROM meal_plan
-- 	WHERE STRFTIME('%Y-%W', day) = STRFTIME('%Y-%W', NEW.day)
-- 		AND type = 'product'
-- 		AND product_id IS NOT NULL
-- 	GROUP BY product_id, product_qu_id;
--
-- 	-- Create a shadow recipe per meal plan recipe
-- 	INSERT INTO recipes
-- 		(id, name, type)
-- 	SELECT (SELECT MIN(id) - 1 FROM recipes), CAST(NEW.day AS TEXT) || '#' || CAST(id AS TEXT), 'mealplan-shadow'
-- 	FROM meal_plan
-- 	WHERE id = NEW.id
-- 		AND type = 'recipe'
-- 		AND recipe_id IS NOT NULL;
--
-- 	INSERT INTO recipes_nestings
-- 		(recipe_id, includes_recipe_id, servings)
-- 	SELECT (SELECT id FROM recipes WHERE name = CAST(NEW.day AS TEXT) || '#' || CAST(meal_plan.id AS TEXT) AND type = 'mealplan-shadow'), recipe_id, recipe_servings
-- 	FROM meal_plan
-- 	WHERE id = NEW.id
-- 		AND type = 'recipe'
-- 		AND recipe_id IS NOT NULL;
--
-- 	-- Enforce "when empty then null" for certain columns
-- 	UPDATE meal_plan
-- 	SET recipe_id = NULL
-- 	WHERE id = NEW.id
-- 		AND IFNULL(recipe_id, '') = '';
--
-- 	UPDATE meal_plan
-- 	SET product_id = NULL
-- 	WHERE id = NEW.id
-- 		AND IFNULL(product_id, '') = '';
--
-- 	UPDATE meal_plan
-- 	SET product_qu_id = NULL
-- 	WHERE id = NEW.id
-- 		AND IFNULL(product_qu_id, '') = '';
-- END;
--
-- NON-OBVIOUS DECISIONS for reviewer, shared by all three of create/update/remove_internal_recipe:
--  * NEW.day / OLD.day (DATE) is compared against and concatenated with recipes.name (TEXT)
--    throughout, so every such use needs an explicit CAST(... AS TEXT) - matching the cast
--    meal_plan_internal_recipe_relation already uses for the same comparison.
--  * "INSERT OR REPLACE" is used only for the mealplan-day recipe, immediately after a DELETE
--    that already removes any existing row of that (name, type); recipes has no UNIQUE
--    constraint on name, only on id, and victual_next_internal_recipe_id() guarantees a fresh
--    id that cannot collide with an existing row (see that function's own comment) - so a
--    plain INSERT is behaviourally identical to "OR REPLACE" here and is used for all three
--    id-minting INSERTs, matching the plain INSERT the original already uses for the
--    mealplan-week and mealplan-shadow recipes.
--  * IFNULL(recipe_id, '') = '' / IFNULL(product_id, '') = '' / IFNULL(product_qu_id, '') = ''
--    guard against a value having been stored as an empty string, which SQLite's loose
--    typing allowed into an INTEGER column but a PostgreSQL INTEGER column can never hold -
--    such an INSERT/UPDATE would already have failed with a type error before this trigger
--    ever ran. The three UPDATE statements are kept (as effectively-dead, harmless
--    "WHERE ... IS NULL" no-ops - a row that is NULL is set to NULL) purely for structural
--    fidelity with the original; they cannot fire in practice under this schema.
--  * STRFTIME('%Y-%W', day) = STRFTIME('%Y-%W', NEW.day) (matching "same year+week as this
--    row") is ported as victual_mealplan_week_name(day) = victual_mealplan_week_name(NEW.day) -
--    comparing the two rows' formatted week-name strings is equivalent to comparing the
--    (year, week) pairs they are built from, since the formatting function is a pure,
--    deterministic mapping.
CREATE OR REPLACE FUNCTION trg_create_internal_recipe() RETURNS TRIGGER AS $$
BEGIN
	-- Create a recipe per day
	DELETE FROM recipes
	WHERE name = CAST(NEW.day AS TEXT)
		AND type = 'mealplan-day';

	INSERT INTO recipes
		(id, name, type)
	VALUES
		(victual_next_internal_recipe_id(), CAST(NEW.day AS TEXT), 'mealplan-day');

	-- Create a recipe per week
	DELETE FROM recipes
	WHERE name = victual_mealplan_week_name(NEW.day)
		AND type = 'mealplan-week';

	INSERT INTO recipes
		(id, name, type)
	VALUES
		(victual_next_internal_recipe_id(), victual_mealplan_week_name(NEW.day), 'mealplan-week');

	-- Delete all current nestings entries for the day and week recipe
	DELETE FROM recipes_nestings
	WHERE recipe_id IN (SELECT id FROM recipes WHERE name = CAST(NEW.day AS TEXT) AND type = 'mealplan-day')
		OR recipe_id IN (SELECT id FROM recipes WHERE name = victual_mealplan_week_name(NEW.day) AND type = 'mealplan-week');

	-- Add all recipes for this day as included recipes in the day-recipe
	INSERT INTO recipes_nestings
		(recipe_id, includes_recipe_id, servings)
	SELECT (SELECT id FROM recipes WHERE name = CAST(NEW.day AS TEXT) AND type = 'mealplan-day'), recipe_id, SUM(recipe_servings)
	FROM meal_plan
	WHERE day = NEW.day
		AND type = 'recipe'
		AND recipe_id IS NOT NULL
	GROUP BY recipe_id;

	-- Add all recipes for this week as included recipes in the week-recipe
	INSERT INTO recipes_nestings
		(recipe_id, includes_recipe_id, servings)
	SELECT (SELECT id FROM recipes WHERE name = victual_mealplan_week_name(NEW.day) AND type = 'mealplan-week'), recipe_id, SUM(recipe_servings)
	FROM meal_plan
	WHERE victual_mealplan_week_name(day) = victual_mealplan_week_name(NEW.day)
		AND type = 'recipe'
		AND recipe_id IS NOT NULL
	GROUP BY recipe_id;

	-- Add all products for this day as ingredients in the day-recipe
	INSERT INTO recipes_pos
		(recipe_id, product_id, amount, qu_id)
	SELECT (SELECT id FROM recipes WHERE name = CAST(NEW.day AS TEXT) AND type = 'mealplan-day'), product_id, SUM(product_amount), product_qu_id
	FROM meal_plan
	WHERE day = NEW.day
		AND type = 'product'
		AND product_id IS NOT NULL
	GROUP BY product_id, product_qu_id;

	-- Add all products for this week as ingredients in the week-recipe
	INSERT INTO recipes_pos
		(recipe_id, product_id, amount, qu_id)
	SELECT (SELECT id FROM recipes WHERE name = victual_mealplan_week_name(NEW.day) AND type = 'mealplan-week'), product_id, SUM(product_amount), product_qu_id
	FROM meal_plan
	WHERE victual_mealplan_week_name(day) = victual_mealplan_week_name(NEW.day)
		AND type = 'product'
		AND product_id IS NOT NULL
	GROUP BY product_id, product_qu_id;

	-- Create a shadow recipe per meal plan recipe
	INSERT INTO recipes
		(id, name, type)
	SELECT victual_next_internal_recipe_id(), CAST(NEW.day AS TEXT) || '#' || CAST(id AS TEXT), 'mealplan-shadow'
	FROM meal_plan
	WHERE id = NEW.id
		AND type = 'recipe'
		AND recipe_id IS NOT NULL;

	INSERT INTO recipes_nestings
		(recipe_id, includes_recipe_id, servings)
	SELECT (SELECT id FROM recipes WHERE name = CAST(NEW.day AS TEXT) || '#' || CAST(meal_plan.id AS TEXT) AND type = 'mealplan-shadow'), recipe_id, recipe_servings
	FROM meal_plan
	WHERE id = NEW.id
		AND type = 'recipe'
		AND recipe_id IS NOT NULL;

	-- Enforce "when empty then null" for certain columns
	UPDATE meal_plan
	SET recipe_id = NULL
	WHERE id = NEW.id
		AND recipe_id IS NULL;

	UPDATE meal_plan
	SET product_id = NULL
	WHERE id = NEW.id
		AND product_id IS NULL;

	UPDATE meal_plan
	SET product_qu_id = NULL
	WHERE id = NEW.id
		AND product_qu_id IS NULL;

	RETURN NULL;
END;
$$ LANGUAGE plpgsql;
