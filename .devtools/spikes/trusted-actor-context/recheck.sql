-- Run as the application login role after recreate.sql.
\set ON_ERROR_STOP on
\pset tuples_only on
SELECT CASE WHEN NOT EXISTS (
	SELECT 1 FROM pg_proc p, aclexplode(COALESCE(p.proacl, acldefault('f', p.proowner))) a
	WHERE p.oid = 'public.add_note(text)'::regprocedure AND a.grantee = 0)
	AND NOT has_function_privilege(current_user, 'public.add_note(text)', 'EXECUTE')
THEN 'ok - a dropped and recreated function has no PUBLIC EXECUTE, and the login role cannot run it'
ELSE 'not ok - recreated function is executable' END AS result;
SELECT 'acl: ' || COALESCE(proacl::TEXT, '(null: built-in defaults)') FROM pg_proc WHERE oid = 'public.add_note(text)'::regprocedure;
