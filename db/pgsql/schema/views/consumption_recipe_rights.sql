-- ADR-0040: every row grants read on one recipe. Global permissions are checked separately.
-- A legacy share for the owner adds no rights and must not duplicate the owner row.
CREATE OR REPLACE VIEW consumption_recipe_rights WITH (security_invoker = true) AS
SELECT id AS recipe_id, owner_user_id AS user_id, true AS is_owner,
	true AS can_consume, true AS can_edit, true AS can_undo, true AS can_share
FROM consumption_recipes
UNION ALL
SELECT s.recipe_id, s.user_id, false, s.can_consume = 1, s.can_edit = 1, s.can_undo = 1, s.can_share = 1
FROM consumption_recipe_shares s
JOIN consumption_recipes r ON r.id = s.recipe_id
WHERE s.user_id <> r.owner_user_id;
