-- Before the cut-over at 0322: baseline.
--
-- Reused by create_internal_recipe / update_internal_recipe / remove_internal_recipe:
-- byte-for-byte the same expression as the join condition in meal_plan_internal_recipe_relation,
-- so this function and that view will always agree on the name of a week's internal recipe.
-- Wraps the existing victual_sqlite_percent_w() helper - see hazard 9 in db/pgsql/README.md.
CREATE OR REPLACE FUNCTION victual_mealplan_week_name(d DATE) RETURNS TEXT AS $$
	SELECT LTRIM(EXTRACT(YEAR FROM d)::integer::text || '-' || LPAD(victual_sqlite_percent_w(d)::text, 2, '0'), '0');
$$ LANGUAGE sql IMMUTABLE;
