-- @depends: victual_auth.pin_service_key
CREATE OR REPLACE TRIGGER pin_service_key AFTER INSERT OR UPDATE OF key_type, user_id ON api_keys
FOR EACH ROW EXECUTE FUNCTION victual_auth.pin_service_key();
