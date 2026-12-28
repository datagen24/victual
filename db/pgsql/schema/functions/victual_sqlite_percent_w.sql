-- Before the cut-over at 0322: baseline.
--
-- Helper for meal_plan_internal_recipe_relation: replicates SQLite's strftime('%W', d),
-- i.e. "week of year, Monday as first day of week 1; days before the first Monday of
-- the year are week 00". PostgreSQL has no equivalent format spec (to_char('WW') is not
-- Monday-based, to_char('IW') is ISO-8601 week numbering which can shift a date into the
-- previous/next year at the boundary - neither matches SQLite's definition).
--
-- NOTE for reviewers: recipes of type 'mealplan-week' get their `name` written by SQL
-- triggers on meal_plan (see migrations/0071.sql, 0073.sql, 0096.sql, 0139.sql) using
-- the same LTRIM(STRFTIME('%Y-%W', ...), '0') expression. Whoever ports those triggers
-- to PostgreSQL MUST reuse this same function (or an expression that produces identical
-- output) or the join in meal_plan_internal_recipe_relation below will silently stop
-- matching rows.
CREATE OR REPLACE FUNCTION victual_sqlite_percent_w(d DATE) RETURNS INTEGER AS $$
	SELECT CASE
		WHEN d < fm.first_monday THEN 0
		ELSE (d - fm.first_monday) / 7 + 1
	END
	FROM (
		SELECT jan1 + ((8 - EXTRACT(ISODOW FROM jan1)::integer) % 7) AS first_monday
		FROM (SELECT make_date(EXTRACT(YEAR FROM d)::integer, 1, 1) AS jan1) j
	) fm;
$$ LANGUAGE sql IMMUTABLE;
