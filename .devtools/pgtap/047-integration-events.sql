-- @runs-as: application
--
-- migrations/0326.pgsql.php, record_integration_event_core() and record_<area>_event() (issue #1179,
-- ADR-0063 decisions 6 and 12): an area records its own events, and nobody records another's.
--
-- No operation records an event through these yet. fixture_as_<area>() runs SQL as that area's owner,
-- which is what a flaw in one of the area's functions would let a caller do.

BEGIN;

SELECT plan(41);

SELECT set_config('probe.prefix', :'role_prefix', true) \g /dev/null

CREATE TEMP TABLE areas AS SELECT area, current_setting('probe.prefix') || area || '_owner' AS owner
FROM unnest(ARRAY['auth', 'access', 'stock', 'household', 'catalog', 'labels']) AS area;

CREATE TEMP VIEW entry_points AS
SELECT p.oid, p.proname::TEXT, p.prosrc, p.proowner, p.proacl, substring(p.proname FROM '^record_(.*)_event$') AS area
FROM pg_proc p WHERE p.pronamespace = 'public'::regnamespace AND p.proname ~ '^record_.*_event(_core)?$';

-- An area's own events ------------------------------------------------------------------------------

SELECT set_config('probe.id', fixture_as_stock($$SELECT public.record_stock_event('fixture.stock_happened', 2, '{"amount": 3}')$$), true) \g /dev/null
SELECT results_eq($$SELECT event_type, event_version, payload::JSONB, attempts, delivered_at IS NULL AND dead_lettered_at IS NULL FROM outbox WHERE id = current_setting('probe.id')::INTEGER$$,
	$$VALUES ('fixture.stock_happened'::TEXT, 2, '{"amount": 3}'::JSONB, 0, true)$$,
	'stock: records its own event, undelivered, and gives back the id of its row');
SELECT lives_ok($$SELECT fixture_as_labels($s$SELECT public.record_labels_event('fixture.labels_happened', 1, '{}')$s$)$$, 'labels: records its own event');

-- The registered contracts also work through their owning areas' existing entry points.
SELECT lives_ok($$SELECT fixture_as_stock($s$SELECT public.record_stock_event('stock.transaction_booked', 1, '{}')$s$)$$,
	'stock: can record its registered v1 booking event');
SELECT lives_ok($$SELECT fixture_as_labels($s$SELECT public.record_labels_event('label.print_requested', 1, '{}')$s$)$$,
	'labels: can record its registered v1 print event');

SAVEPOINT undone;
SELECT fixture_as_stock($$SELECT public.record_stock_event('fixture.stock_happened', 1, '{"undone": true}')$$) \g /dev/null
ROLLBACK TO undone;
SELECT is((SELECT count(*)::INTEGER FROM outbox WHERE payload LIKE '%undone%'), 0, 'an event goes with the transaction that recorded it');

INSERT INTO outbox (event_type, payload) VALUES ('fixture.by_the_host', '{}');
SELECT results_eq($$SELECT event_version FROM outbox WHERE event_type = 'fixture.by_the_host'$$, 'VALUES (NULL::INTEGER)', 'the host still writes its own events, without a version');

-- What is refused -----------------------------------------------------------------------------------

SELECT throws_ok(format('SELECT fixture_as_%s(%L)', area, format('SELECT public.record_%s_event(%L, 1, %L)', area, 'fixture.stock_happened', '{}')), '42501',
	'victual: the integration event fixture.stock_happened belongs to stock, not to ' || area, area || ': cannot record an event of the stock area through its own function')
FROM areas WHERE area <> 'stock' ORDER BY area;
SELECT throws_ok($$SELECT fixture_as_stock($s$SELECT public.record_stock_event('fixture.labels_happened', 1, '{}')$s$)$$, '42501',
	'victual: the integration event fixture.labels_happened belongs to labels, not to stock', 'stock: cannot record an event of the labels area through its own function');
SELECT throws_ok($$SELECT fixture_as_stock($s$SELECT public.record_labels_event('fixture.labels_happened', 1, '{}')$s$)$$, '42501',
	'permission denied for function record_labels_event', 'stock: cannot execute the function of the labels area');
SELECT throws_ok($$SELECT fixture_as_stock($s$SELECT public.record_stock_event('fixture.stock_happened', NULL, '{}')$s$)$$, '22023',
	'victual: the integration event fixture.stock_happened has no version', 'an event without a version is refused');
SELECT throws_ok($$SELECT fixture_as_stock($s$SELECT public.record_stock_event('fixture.stock_happened', 3, '{}')$s$)$$, '22023',
	'victual: version 3 of the integration event fixture.stock_happened is not registered', 'a version nobody registered is refused');
SELECT throws_ok($$SELECT fixture_as_stock($s$SELECT public.record_stock_event('fixture.unknown', 1, '{}')$s$)$$, '22023',
	'victual: version 1 of the integration event fixture.unknown is not registered', 'a type nobody registered is refused');
SELECT throws_ok($$SELECT fixture_as_stock($s$SELECT public.record_stock_event(NULL, 1, '{}')$s$)$$, '22023', NULL, 'no type is refused');
SELECT throws_ok(format('SELECT fixture_as_stock(%L)', format('SELECT public.record_stock_event(%L, 1, %s)', 'fixture.stock_happened', payload)), '22023',
	'victual: the payload of the integration event fixture.stock_happened is not a JSON object', 'a payload of ' || payload || ' is refused')
FROM unnest(ARRAY['NULL', '''[1]''', '''"text"''']) AS payload;

-- Temporary tables of the same names, which only an unqualified name would find.
CREATE TEMP TABLE event_types (event_type TEXT, area TEXT, versions INTEGER[]);
INSERT INTO event_types VALUES ('fixture.shadowed', 'stock', '{1}');
SELECT throws_ok($$SELECT fixture_as_stock($s$SELECT public.record_stock_event('fixture.shadowed', 1, '{}')$s$)$$, '22023', NULL,
	'a temporary table cannot register an event');

-- Who may do what -----------------------------------------------------------------------------------

SELECT set_eq('SELECT area FROM entry_points WHERE area IS NOT NULL', 'SELECT area FROM areas', 'functions: every area has one');
SELECT is((SELECT count(*)::INTEGER FROM entry_points WHERE area IS NULL), 1, 'functions: they share one core');
SELECT is_empty('SELECT proname FROM entry_points WHERE pg_get_userbyid(proowner) <> current_setting(''probe.prefix'') || ''events_owner''', 'functions: the events owner owns them all');
SELECT results_eq('SELECT count(DISTINCT replace(prosrc, '''''''' || area || '''''''', ''''''<area>''''''))::INTEGER, count(*) FILTER (WHERE prosrc LIKE ''%('''''' || area || '''''',%'')::INTEGER FROM entry_points WHERE area IS NOT NULL',
	'VALUES (1, 6)', 'functions: each names its own area, and they differ in nothing else');
SELECT set_eq($$SELECT e.proname, a.grantee::regrole::TEXT FROM entry_points e, aclexplode(coalesce(e.proacl, acldefault('f', e.proowner))) AS a WHERE a.grantee <> e.proowner$$,
	$$SELECT 'record_' || area || '_event', quote_ident(owner) FROM areas$$,
	'functions: the owner of the area may execute its function, and nobody else may execute any');
SELECT is_empty('SELECT proname FROM entry_points WHERE has_function_privilege(oid, ''EXECUTE'')', 'application: may execute none of them');
SELECT is_empty('SELECT area FROM areas WHERE has_any_column_privilege(owner, ''public.outbox'', ''SELECT, INSERT, UPDATE'') OR has_table_privilege(owner, ''public.outbox'', ''DELETE, TRUNCATE'')',
	'area owners: none can read or write the outbox');
SELECT throws_ok(format('SELECT fixture_as_%s(%L)', area, 'INSERT INTO public.outbox (event_type, payload) VALUES (''x'', ''{}'')'), '42501', NULL, area || ': is refused when it tries')
FROM areas ORDER BY area;
SELECT throws_ok(format('SELECT fixture_as_%s(%L)', area, 'SELECT public.record_integration_event_core(''stock'', ''fixture.stock_happened'', 1, ''{}'')'), '42501',
	'permission denied for function record_integration_event_core', area || ': cannot name an area to the core')
FROM areas ORDER BY area;
SELECT ok(NOT has_table_privilege('victual_auth.event_types', 'SELECT, INSERT, UPDATE, DELETE, TRUNCATE'), 'application: can neither read nor change the event types');

SELECT * FROM finish();
ROLLBACK;
