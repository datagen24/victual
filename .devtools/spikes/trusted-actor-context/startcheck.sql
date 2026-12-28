-- The host's start check (ADR-0063 decision 3): run once at start, on the host's own
-- connection, before it reports ready. It applies record()'s step 1 conditions to the session
-- role and compares it with the configured application role, and names the cause.
--
--   psql -v r_app=<configured application role> -f startcheck.sql   (as whatever the host connects as)
--
-- The configured name comes from the host's configuration, not from the database, so a role
-- with nothing beyond CONNECT gets its cause too. The context-table check runs last, only for
-- the configured role, because looking the table up needs USAGE on victual_auth.
\set ON_ERROR_STOP on
\pset tuples_only on
\pset format unaligned
SELECT CASE
	WHEN r.rolsuper THEN format('not ready: session role %s is a superuser', session_user)
	WHEN r.rolbypassrls THEN format('not ready: session role %s has BYPASSRLS', session_user)
	WHEN session_user <> :'r_app'
		THEN format('not ready: wrong role: session role %s is not the configured application role %s', session_user, :'r_app')
	WHEN has_table_privilege(session_user, 'victual_auth.principal_context', 'INSERT, UPDATE, DELETE, TRUNCATE')
		THEN format('not ready: wrong role: session role %s can write the principal context', session_user)
	ELSE format('ready: session role %s', session_user)
END
FROM pg_catalog.pg_roles r WHERE r.rolname = session_user;
