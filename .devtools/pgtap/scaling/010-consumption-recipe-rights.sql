-- The recipe list reads owner and share rows for one caller. A single-recipe check reads
-- that caller's rights after locking the recipe. Grow both tables together.
BEGIN;

\ir ../lib/scaling.sql

SELECT plan(2);
INSERT INTO users (username, password) VALUES ('scale rights owner', 'fixture'), ('scale rights member', 'fixture');

CREATE FUNCTION pg_temp.add_recipes() RETURNS void LANGUAGE sql AS $$
	WITH added AS (
		INSERT INTO consumption_recipes (owner_user_id, name)
		SELECT u.id, 'Scale recipe ' || n FROM generate_series(1, 512) n
		JOIN users u ON u.username = CASE WHEN n % 2 = 0 THEN 'scale rights owner' ELSE 'scale rights member' END
		RETURNING id, owner_user_id
	)
	INSERT INTO consumption_recipe_shares (recipe_id, user_id, can_consume)
	SELECT added.id, u.id, 1 FROM added JOIN users u ON u.id <> added.owner_user_id
	WHERE u.username IN ('scale rights owner', 'scale rights member')
$$;

SELECT pg_temp.add_recipes();
ANALYZE consumption_recipes;
ANALYZE consumption_recipe_shares;

SELECT pg_temp.scales_linearly('consumption_recipe_rights', format(
	'SELECT r.*, rights.* FROM consumption_recipes r JOIN consumption_recipe_rights rights ON rights.recipe_id = r.id
	 WHERE rights.user_id = %s ORDER BY lower(r.name), r.id', (SELECT id FROM users WHERE username = 'scale rights member')),
	grow => 'SELECT pg_temp.add_recipes()', size_query => 'SELECT count(*) FROM consumption_recipe_shares');
SELECT pg_temp.scales_linearly('consumption_recipe_rights', format(
	'SELECT * FROM consumption_recipe_rights WHERE recipe_id = %s AND user_id = %s',
	(SELECT min(recipe_id) FROM consumption_recipe_shares WHERE user_id = (SELECT id FROM users WHERE username = 'scale rights member')),
	(SELECT id FROM users WHERE username = 'scale rights member')),
	grow => 'SELECT pg_temp.add_recipes()', size_query => 'SELECT count(*) FROM consumption_recipe_shares');

SELECT * FROM pg_temp.scaling_results();
SELECT * FROM finish();
ROLLBACK;
