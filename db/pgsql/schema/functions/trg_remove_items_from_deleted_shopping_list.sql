-- Before the cut-over at 0322: baseline.
CREATE OR REPLACE FUNCTION trg_remove_items_from_deleted_shopping_list() RETURNS TRIGGER AS $$
BEGIN
	DELETE FROM shopping_list WHERE shopping_list_id = OLD.id;

	RETURN NULL;
END;
$$ LANGUAGE plpgsql;
