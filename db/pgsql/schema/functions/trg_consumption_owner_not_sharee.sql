-- Before the cut-over at 0322: 0305.
CREATE OR REPLACE FUNCTION trg_consumption_owner_not_sharee() RETURNS TRIGGER AS $$
BEGIN
	IF EXISTS (SELECT 1 FROM consumption_recipe_shares WHERE recipe_id = NEW.id AND user_id = NEW.owner_user_id) THEN
		RAISE EXCEPTION 'The new owner of a consumption recipe must not hold a share on it'
			USING ERRCODE = '23514';
	END IF;
	RETURN NEW;
END;
$$ LANGUAGE plpgsql;
