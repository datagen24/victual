-- Before the cut-over at 0322: 0305.
CREATE OR REPLACE TRIGGER consumption_share_not_owner BEFORE INSERT OR UPDATE OF recipe_id, user_id ON consumption_recipe_shares
FOR EACH ROW EXECUTE FUNCTION trg_consumption_share_not_owner();
