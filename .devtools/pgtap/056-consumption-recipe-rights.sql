-- ADR-0040: one row per owner or named share, independent of global grants.
BEGIN;
SELECT plan(5);

INSERT INTO users (username, password) VALUES ('c56 owner', 'fixture'), ('c56 member', 'fixture');
CREATE TEMP TABLE rights_recipe AS
WITH recipe AS (
	INSERT INTO consumption_recipes (owner_user_id, name)
	SELECT id, 'Rights test' FROM users WHERE username = 'c56 owner' RETURNING id
)
SELECT id FROM recipe;
INSERT INTO consumption_recipe_shares (recipe_id, user_id, can_consume, can_undo)
SELECT r.id, u.id, 1, 1 FROM rights_recipe r, users u WHERE u.username = 'c56 member';

SELECT results_eq(
	$$SELECT u.username, v.is_owner, v.can_consume, v.can_edit, v.can_undo, v.can_share
		FROM consumption_recipe_rights v JOIN users u ON u.id = v.user_id
		WHERE v.recipe_id = (SELECT id FROM rights_recipe) ORDER BY u.username$$,
	$$VALUES ('c56 member'::text, false, true, false, true, false), ('c56 owner', true, true, true, true, true)$$,
	'Only the owner and member have a row, with their respective rights');
SELECT ok('security_invoker=true' = ANY((SELECT reloptions FROM pg_class WHERE oid = 'consumption_recipe_rights'::regclass)::text[]),
	'The rights view reads its tables as the caller');

DELETE FROM consumption_recipe_shares WHERE recipe_id = (SELECT id FROM rights_recipe);
SELECT is((SELECT count(*) FROM consumption_recipe_rights WHERE recipe_id = (SELECT id FROM rights_recipe)), 1::bigint, 'Revocation leaves only the owner');
DELETE FROM consumption_recipes WHERE id = (SELECT id FROM rights_recipe);
SELECT is_empty('SELECT * FROM consumption_recipe_rights WHERE recipe_id = (SELECT id FROM rights_recipe)', 'Deleting the recipe removes all rights');

-- Replay the managed view against a legacy snapshot where the owner also has a share.
-- The fixture tables and view exist only in this session.
CREATE TEMP TABLE consumption_recipes (id integer, owner_user_id integer);
CREATE TEMP TABLE consumption_recipe_shares
	(recipe_id integer, user_id integer, can_consume smallint, can_edit smallint, can_undo smallint, can_share smallint);
INSERT INTO pg_temp.consumption_recipes VALUES (1, 2);
INSERT INTO pg_temp.consumption_recipe_shares VALUES (1, 2, 0, 0, 0, 0);
SET LOCAL search_path = pg_temp, public;
\ir ../../db/pgsql/schema/views/consumption_recipe_rights.sql

SELECT results_eq(
	'SELECT recipe_id, user_id, is_owner, can_consume, can_edit, can_undo, can_share FROM pg_temp.consumption_recipe_rights',
	'VALUES (1, 2, true, true, true, true, true)',
	'A legacy share for the owner gives one row with every right');

SELECT * FROM finish();
ROLLBACK;
