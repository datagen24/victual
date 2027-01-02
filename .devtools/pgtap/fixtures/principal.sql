-- What the files with the line "-- @runs-as: application" read, committed by the migrating
-- role before they run (ADR-0063 decision 12). Loaded once into a database of its own.
--
--   psql -v ON_ERROR_STOP=1 -v role_prefix=victual_ -f principal.sql
--
-- fixture_* functions stand in for what no migration has added yet. Each goes through the real
-- victual_auth functions, and is replaced by the real thing's own tests when that lands:
--
--   fixture_note_add()        a domain write behind require_write() (issues 1167 to 1172)
--   fixture_notes             a table whose direct writes were revoked (issue 1182)
--   fixture_read_policy()     the read-policy function (issue 1180)
--   fixture_as_<area>()       a function of that area, with a flaw that runs any SQL it is given
--   fixture.* event types     additional versions for testing the area and version checks
\set ON_ERROR_STOP on
SELECT :'role_prefix' || 'app' AS app, :'role_prefix' || 'auth_owner' AS auth_owner, :'role_prefix' || 'stock_owner' AS stock_owner \gset

BEGIN;

-- 9001 holds ADMIN, 9002 may only read stock, 9003 is disabled and holds ADMIN.
INSERT INTO users (id, username, password, disabled_at) VALUES
	(9001, 'principal-admin', 'x', NULL), (9002, 'principal-reader', 'x', NULL), (9003, 'principal-disabled', 'x', now());
INSERT INTO user_permissions (user_id, permission_id)
SELECT v.user_id, h.id FROM (VALUES (9001, 'ADMIN'), (9002, 'STOCK_VIEW'), (9003, 'ADMIN')) AS v(user_id, name) JOIN permission_hierarchy h ON h.name = v.name;
-- 9004 holds a role and one permission of its own, so that both ways of holding a leaf are met.
INSERT INTO users (id, username, password) VALUES (9004, 'principal-child', 'x');
INSERT INTO user_roles (user_id, role_id) SELECT 9004, id FROM roles WHERE code = 'CHILD';
INSERT INTO user_permissions (user_id, permission_id) SELECT 9004, id FROM permission_hierarchy WHERE name = 'RECIPES';
-- Even a session row left in the database must not let an agent log in.
INSERT INTO users (id, username, kind, administrator_id, password, password_unusable)
VALUES (9005, 'principal-agent', 'agent', 9001, '', 1);

-- A real delegated credential for both the direct and pooled tests.
INSERT INTO user_identities (issuer, subject, user_id) VALUES
	('https://issuer.invalid', 'principal-admin', 9001),
	('https://issuer.invalid', 'principal-reader', 9002);
INSERT INTO oauth_clients (id, client_id, slot, redirect_uris, scopes, registration_token) VALUES
	(9070, 'principal-client', 'slot-70', '{https://client.invalid/callback}', '{victual:read.all,victual:stock}', 'test');
INSERT INTO oauth_grants (id, oauth_client_id, user_id, scope_ceiling) VALUES
	(9071, 9070, 9001, '{victual:read.all,victual:stock}'),
	(9072, 9070, 9002, '{victual:read.base,victual:stock}');

INSERT INTO sessions (id, session_key, user_id, expires) VALUES
	(9011, 'principal-1', 9001, now() + interval '1 day'),
	(9012, 'principal-2', 9002, now() + interval '1 day'),
	(9013, 'principal-3', 9003, now() + interval '1 day'),
	(9014, 'principal-4', 9001, now() - interval '1 second'),
	(9015, 'principal-5', 9001, NULL),
	(9016, 'principal-6', 9004, now() + interval '1 day'),
	(9017, 'principal-7', 9005, now() + interval '1 day');

INSERT INTO api_keys (id, api_key, user_id, expires, key_type, read_only) VALUES
	(9021, 'principal-default', 9001, now() + interval '1 day', 'default', 0),
	(9022, 'principal-mcp', 9002, now() + interval '1 day', 'mcp', 0),
	(9023, 'principal-read-only', 9001, now() + interval '1 day', 'default', 1),
	(9024, 'principal-expired', 9001, now() - interval '1 second', 'default', 0),
	(9025, 'principal-disabled-owner', 9003, now() + interval '1 day', 'default', 0),
	(9026, 'principal-unknown-type', 9001, now() + interval '1 day', 'not-a-type', 0),
	(9027, 'principal-agent-key', 9005, now() + interval '1 day', 'default', 0),
	-- The administrator owns every special-purpose key.
	(9031, 'principal-calendar', 9001, now() + interval '1 day', 'special-purpose-calendar-ical', 0),
	(9032, 'principal-worker', 9001, now() + interval '1 day', 'label-worker', 0),
	(9033, 'principal-verifier', 9001, now() + interval '1 day', 'label-verifier', 0),
	(9034, 'principal-renderer', 9001, now() + interval '1 day', 'label-renderer', 0),
	(9035, 'principal-renderer-expired', 9001, now() - interval '1 second', 'label-renderer', 0),
	(9036, 'principal-calendar-disabled-owner', 9003, now() + interval '1 day', 'special-purpose-calendar-ical', 0),
	(9037, 'principal-worker-rotated', 9001, now() + interval '1 day', 'label-worker', 0),
	(9038, 'principal-worker-unpaired', 9001, now() + interval '1 day', 'label-worker', 0),
	(9039, 'principal-worker-session-over', 9001, now() + interval '1 day', 'label-worker', 0),
	(9040, 'principal-worker-inactive', 9001, now() + interval '1 day', 'label-worker', 0);
INSERT INTO api_keys (id, api_key, user_id, expires, key_type, scoped, read_only) VALUES
	(9028, 'principal-scoped', 9001, now() + interval '1 day', 'default', 1, 0),
	(9029, 'principal-scoped-mcp', 9001, now() + interval '1 day', 'mcp', 1, 0),
	(9030, 'principal-empty', 9001, now() + interval '1 day', 'default', 1, 0),
	(9043, 'principal-scoped-reader', 9002, now() + interval '1 day', 'mcp', 1, 1);
INSERT INTO api_key_permissions (api_key_id, permission_id)
SELECT v.api_key_id, h.id FROM (VALUES (9028, 'STOCK_VIEW'), (9029, 'STOCK_PURCHASE'),
	(9043, 'STOCK_VIEW'), (9043, 'STOCK_PURCHASE')) v(api_key_id, name)
JOIN permission_hierarchy h ON h.name = v.name;
INSERT INTO label_workers (id, name, configuration_mode, active) VALUES (9041, 'principal-active', 'paired', 1), (9042, 'principal-inactive', 'declared', 0);
INSERT INTO label_worker_sessions (id, worker_id, created_by_user_id, expires_at, revoked_at) VALUES
	(9051, 9041, 9001, now() + interval '1 day', NULL),
	(9052, 9041, 9001, now() + interval '1 day', now()),
	(9053, 9041, 9001, now() - interval '1 second', NULL);
INSERT INTO label_worker_credentials (api_key_id, worker_id, session_id, consumed_at) VALUES
	(9032, 9041, 9051, NULL), (9034, 9041, NULL, NULL),
	(9037, 9041, 9051, now()), (9038, 9041, 9052, NULL), (9039, 9041, 9053, NULL), (9040, 9042, NULL, NULL);

CREATE TABLE fixture_notes (id INTEGER GENERATED ALWAYS AS IDENTITY PRIMARY KEY, body TEXT NOT NULL, principal_type TEXT NOT NULL, user_id INTEGER, service_account_id INTEGER);
REVOKE ALL ON fixture_notes FROM :"app";
GRANT SELECT ON fixture_notes TO :"app";
GRANT SELECT, INSERT ON fixture_notes TO :"stock_owner";

GRANT USAGE, CREATE ON SCHEMA public TO :"auth_owner", :"stock_owner";

SET LOCAL ROLE :"auth_owner";
CREATE FUNCTION public.fixture_read_policy() RETURNS BOOLEAN
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $fn$ SELECT victual_auth.holds('STOCK_VIEW') $fn$;
-- The control: the same question with nothing qualified and no search_path, which a temporary table
-- can answer. It shows that the shadowing assertions are able to fail.
CREATE FUNCTION public.fixture_unsafe_holds(p_user_id INTEGER, p_leaf TEXT) RETURNS BOOLEAN
LANGUAGE sql STABLE SECURITY DEFINER AS $fn$
	SELECT EXISTS (SELECT 1 FROM user_permissions_resolved WHERE user_id = p_user_id AND permission_name = p_leaf)
$fn$;
GRANT EXECUTE ON FUNCTION public.fixture_read_policy(), public.fixture_unsafe_holds(INTEGER, TEXT) TO :"app";

SET LOCAL ROLE :"stock_owner";
CREATE FUNCTION public.fixture_note_add(p_body TEXT) RETURNS INTEGER
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $fn$
DECLARE
	v_principal victual_auth.principal_context := victual_auth.require_write('STOCK_PURCHASE');
	v_id INTEGER;
BEGIN
	INSERT INTO public.fixture_notes (body, principal_type, user_id, service_account_id)
	VALUES (p_body, v_principal.principal_type, v_principal.user_id, v_principal.service_account_id) RETURNING id INTO v_id;
	RETURN v_id;
END
$fn$;
GRANT EXECUTE ON FUNCTION public.fixture_note_add(TEXT) TO :"app";
-- Opened to everyone, dropped, and made again by somebody who forgot the REVOKE.
CREATE FUNCTION public.fixture_recreated() RETURNS INTEGER LANGUAGE sql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS 'SELECT 1';
GRANT EXECUTE ON FUNCTION public.fixture_recreated() TO PUBLIC;
DROP FUNCTION public.fixture_recreated();
CREATE FUNCTION public.fixture_recreated() RETURNS INTEGER LANGUAGE sql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS 'SELECT 1';

RESET ROLE;
INSERT INTO victual_auth.event_types (event_type, area, versions) VALUES ('fixture.stock_happened', 'stock', '{1,2}'), ('fixture.labels_happened', 'labels', '{1}');
SELECT set_config('fixture.prefix', :'role_prefix', true) \g /dev/null
DO $do$
DECLARE
	v_area TEXT;
BEGIN
	FOREACH v_area IN ARRAY ARRAY['auth', 'access', 'stock', 'household', 'catalog', 'labels'] LOOP
		EXECUTE format('GRANT CREATE ON SCHEMA public TO %I', current_setting('fixture.prefix') || v_area || '_owner');
		EXECUTE format('SET LOCAL ROLE %I', current_setting('fixture.prefix') || v_area || '_owner');
		EXECUTE format('CREATE FUNCTION public.fixture_as_%s(p_sql TEXT) RETURNS TEXT LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp
			AS $fn$ DECLARE v_result TEXT; BEGIN EXECUTE p_sql INTO v_result; RETURN v_result; END $fn$', v_area);
		EXECUTE format('GRANT EXECUTE ON FUNCTION public.fixture_as_%s(TEXT) TO %I', v_area, current_setting('fixture.prefix') || 'app');
		RESET ROLE;
		EXECUTE format('REVOKE CREATE ON SCHEMA public FROM %I', current_setting('fixture.prefix') || v_area || '_owner');
	END LOOP;
END
$do$;
COMMIT;
