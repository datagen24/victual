CREATE OR REPLACE TRIGGER guard_auth_audit BEFORE UPDATE OR DELETE ON victual_auth.auth_audit
FOR EACH ROW EXECUTE FUNCTION public.guard_auth_audit();
