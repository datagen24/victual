-- Before the cut-over at 0322: 0305.
CREATE OR REPLACE FUNCTION trg_consumption_share_not_owner() RETURNS TRIGGER AS $$
BEGIN
	IF EXISTS (SELECT 1 FROM consumption_recipes WHERE id = NEW.recipe_id AND owner_user_id = NEW.user_id) THEN
		RAISE EXCEPTION 'A share cannot name the owner of the consumption recipe'
			USING ERRCODE = '23514';
	END IF;
	RETURN NEW;
END;
$$ LANGUAGE plpgsql;
