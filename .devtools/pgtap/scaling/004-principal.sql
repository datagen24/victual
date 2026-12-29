-- victual_auth.holds against the number of users and of grants (ADR-0063, issues #1159 and #1179).
--
-- A page can ask it thirty times. It walks from the leaf up through permission_hierarchy, and must
-- not read every user's grants on the way.
--
-- The principal is established first: a transaction gets one before its first savepoint or not at
-- all, and the helper measures inside savepoints.
BEGIN;

SELECT plan(4);

INSERT INTO users (id, username, password) VALUES (9001, 'scaling principal', 'x');
INSERT INTO sessions (id, session_key, user_id, expires) VALUES (9001, 'scaling principal', 9001, now() + interval '1 day');
INSERT INTO user_permissions (user_id, permission_id) SELECT 9001, id FROM permission_hierarchy WHERE name = 'STOCK_VIEW';

SELECT quote_ident(role_name) AS app FROM victual_auth.role_binding WHERE purpose = 'app' \gset
SET SESSION AUTHORIZATION :app;
SELECT victual_auth.establish_session(9001);
RESET SESSION AUTHORIZATION;

\ir ../lib/scaling.sql

INSERT INTO users (id, username, password) SELECT 10000 + n, 'scaling principal ' || n, 'x' FROM generate_series(1, 300) n;
INSERT INTO user_permissions (user_id, permission_id)
SELECT u.id, h.id FROM users u CROSS JOIN permission_hierarchy h WHERE u.id > 10000 AND h.id % 10 = u.id % 10;
ANALYZE users;
ANALYZE user_permissions;

SELECT is(victual_auth.holds('STOCK_VIEW'), true, 'the principal holds what it was granted');
SELECT is(victual_auth.holds('ADMIN'), false, 'and not what others were');

CREATE FUNCTION pg_temp.double_grants() RETURNS VOID LANGUAGE sql AS $$
	INSERT INTO users (id, username, password) SELECT id + 10000, username || ' again', 'x' FROM users WHERE id > 10000;
	INSERT INTO user_permissions (user_id, permission_id) SELECT user_id + 10000, permission_id FROM user_permissions WHERE user_id > 10000;
$$;

SELECT pg_temp.scales_linearly('holds', 'SELECT victual_auth.holds(''STOCK_VIEW'')', grow => 'SELECT pg_temp.double_grants()',
	measure => 'reads', size_query => 'SELECT COUNT(*) FROM user_permissions', max_exponent => 0.5);
SELECT pg_temp.exceeds_bound('Negative control: a read of every grant', 'SELECT COUNT(*) FROM user_permissions', grow => 'SELECT pg_temp.double_grants()',
	measure => 'reads', size_query => 'SELECT COUNT(*) FROM user_permissions', min_exponent => 0.5);
SELECT * FROM pg_temp.scaling_results();

SELECT * FROM finish();
ROLLBACK;
