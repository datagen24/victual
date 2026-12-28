-- Before the cut-over at 0322: 0305.
CREATE OR REPLACE TRIGGER consumption_owner_not_sharee BEFORE UPDATE OF owner_user_id ON consumption_recipes
FOR EACH ROW EXECUTE FUNCTION trg_consumption_owner_not_sharee();
