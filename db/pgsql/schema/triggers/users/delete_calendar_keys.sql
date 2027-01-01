CREATE OR REPLACE TRIGGER delete_calendar_keys AFTER DELETE ON users
FOR EACH ROW EXECUTE FUNCTION trg_delete_calendar_keys();
