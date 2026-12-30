-- Issue #1160: explicit user settings, including stored NULL, override synced defaults.
BEGIN;

SELECT plan(10);

INSERT INTO users (id, username, password) VALUES
	(909001, 'settings overrides', 'fixture'),
	(909002, 'settings defaults', 'fixture');
INSERT INTO user_settings_defaults (key, value) VALUES
	('pgtap_setting', 'default'),
	('pgtap_null_setting', 'non-null default');
INSERT INTO user_settings (user_id, key, value) VALUES
	(909001, 'pgtap_setting', ''),
	(909001, 'pgtap_null_setting', NULL),
	(909001, 'pgtap_custom_setting', 'custom'),
	(909003, 'pgtap_setting', 'orphan');

SELECT results_eq(
	$$ SELECT key, value, is_override FROM user_settings_resolved
	   WHERE user_id = 909001 AND key LIKE 'pgtap_%' ORDER BY key $$,
	$$ VALUES ('pgtap_custom_setting', 'custom', true), ('pgtap_null_setting', NULL, true), ('pgtap_setting', '', true) $$,
	'stored values, including NULL and custom keys, each appear once');
SELECT results_eq(
	$$ SELECT key, value, is_override FROM user_settings_resolved
	   WHERE user_id = 909002 AND key LIKE 'pgtap_%' ORDER BY key $$,
	$$ VALUES ('pgtap_null_setting', 'non-null default', false), ('pgtap_setting', 'default', false) $$,
	'a second user receives only the synced defaults for those keys');
SELECT results_eq(
	$$ SELECT value, is_override FROM user_settings_resolved WHERE user_id = 909003 AND key = 'pgtap_setting' $$,
	$$ VALUES ('orphan', true) $$,
	'a stored override still exists when the user row is absent');
SELECT is_empty(
	$$ SELECT value FROM user_settings_resolved WHERE user_id = 909002 AND key = 'pgtap_unknown_setting' $$,
	'an unspecified key has no row');
SELECT is_empty(
	$$ SELECT value FROM user_settings_resolved WHERE user_id = 909002 AND key = 'pgtap_setting' AND is_override IS TRUE $$,
	'the host can distinguish missing overrides from a synced default');
SELECT ok(
	(SELECT reloptions @> ARRAY['security_invoker=true'] FROM pg_class WHERE oid = 'user_settings_resolved'::regclass),
	'the view uses the caller’s existing privileges');
SELECT ok(has_table_privilege(:'app_login', 'user_settings_resolved', 'SELECT'), 'the application can read the view');

\ir lib/scaling.sql

INSERT INTO users (id, username, password)
SELECT n, 'settings scaling ' || n, 'fixture'
FROM generate_series(910001, 915000) AS n;
INSERT INTO user_settings (user_id, key, value)
SELECT n, 'pgtap_setting', 'unrelated'
FROM generate_series(910001, 915000) AS n;
ANALYZE users;
ANALYZE user_settings;

CREATE FUNCTION pg_temp.grow_user_settings() RETURNS VOID LANGUAGE sql AS $$
	INSERT INTO users (id, username, password)
	SELECT id + 5000, username || ' copy', password FROM users WHERE id BETWEEN 910001 AND 915000;
	INSERT INTO user_settings (user_id, key, value)
	SELECT user_id + 5000, key, value FROM user_settings WHERE user_id BETWEEN 910001 AND 915000;
	ANALYZE users;
	ANALYZE user_settings;
$$;

SELECT pg_temp.scales_linearly('user_settings_resolved', 'SELECT key, value FROM user_settings_resolved WHERE user_id = 909001 AND is_override IS TRUE',
	grow => 'SELECT pg_temp.grow_user_settings()', measure => 'reads',
	size_query => 'SELECT COUNT(*) FROM user_settings', max_exponent => 0.5);
SELECT pg_temp.scales_linearly('user_settings_resolved', 'SELECT key, value FROM user_settings_resolved WHERE user_id = 909002',
	grow => 'SELECT pg_temp.grow_user_settings()', measure => 'reads',
	size_query => 'SELECT COUNT(*) FROM user_settings', max_exponent => 0.5);
SELECT pg_temp.exceeds_bound('Negative control: scan all settings', 'SELECT COUNT(value) FROM user_settings',
	grow => 'SELECT pg_temp.grow_user_settings()', measure => 'reads',
	size_query => 'SELECT COUNT(*) FROM user_settings', min_exponent => 0.5);
SELECT * FROM pg_temp.scaling_results();

SELECT * FROM finish();
ROLLBACK;
