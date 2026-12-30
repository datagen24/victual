-- Issue 1178. Rehearse the data migration on pending, delivered and dead-lettered events.
BEGIN;
\ir lib/scaling.sql
SELECT plan(8);

SELECT results_eq($$SELECT event_type, area, versions FROM victual_auth.event_types
    WHERE event_type IN ('stock.transaction_booked', 'label.print_requested') ORDER BY event_type$$,
    $$VALUES ('label.print_requested'::TEXT, 'labels'::TEXT, ARRAY[1]), ('stock.transaction_booked', 'stock', ARRAY[1])$$,
    'the release registers v1 for each owning area');
DELETE FROM victual_auth.event_types WHERE event_type IN ('stock.transaction_booked', 'label.print_requested');
ALTER TABLE outbox DISABLE TRIGGER outbox_version_legacy_event;
INSERT INTO outbox (id, event_type, event_version, payload, delivered_at, dead_lettered_at, attempts, last_error) VALUES
    (-1, 'stock.transaction_booked', NULL, '{"event_id":"historical"}', '2025-05-01', NULL, 2, NULL),
    (-2, 'label.print_requested', NULL, '{"artifact":{"id":12}}', NULL, NULL, 1, 'retry'),
    (-3, 'stock.transaction_booked', NULL, 'unreadable historical payload', NULL, '2025-05-02', 3, 'invalid payload'),
    (-4, 'stock.transaction_booked', 17, '{}', NULL, NULL, 0, NULL),
    (-5, 'fixture.unregistered', NULL, '{}', NULL, NULL, 0, NULL);
INSERT INTO label_workers (id, name, configuration_mode) VALUES (-1, 'event migration', 'paired');
INSERT INTO print_jobs (id, outbox_id, printer_id, label_uid) VALUES (-1, -2, 1, '0000000000000');
INSERT INTO print_attempts (id, outbox_id, job_id, attempt_number, worker_id, lease_expires_at, lease_hard_deadline, acknowledged_on)
    VALUES (-1, -2, -1, 1, -1, now(), now(), 'report');
CREATE TEMP TABLE before_backfill AS SELECT to_jsonb(o) - 'event_version' AS record FROM outbox o WHERE id < 0;
\ir ../../migrations/0332.pgsql.sql
ALTER TABLE outbox ENABLE TRIGGER outbox_version_legacy_event;
SELECT results_eq('SELECT id, event_version FROM outbox WHERE id < 0 ORDER BY id',
    'VALUES (-5, NULL::INTEGER), (-4, 17), (-3, 1), (-2, 1), (-1, 1)',
    'backfill versions only unversioned stock and label rows, including terminal deliveries');
SELECT set_eq($$SELECT to_jsonb(o) - 'event_version' FROM outbox o WHERE id < 0$$,
    'SELECT record FROM before_backfill', 'backfill preserves IDs, raw payload bytes, timestamps and delivery history');
SELECT results_eq('SELECT j.outbox_id, a.outbox_id FROM print_jobs j JOIN print_attempts a ON a.job_id = j.id WHERE j.id = -1',
    'VALUES (-2, -2)', 'the print job and its attempt still refer to the original event');

INSERT INTO outbox (id, event_type, payload) VALUES (-6, 'stock.transaction_booked', '{}'), (-7, 'label.print_requested', '{}'), (-8, 'fixture.unknown', '{}');
INSERT INTO outbox (id, event_type, event_version, payload) VALUES (-9, 'stock.transaction_booked', 18, '{}'), (-10, 'label.print_requested', 1, '{}');
SELECT results_eq('SELECT id, event_version FROM outbox WHERE id <= -6 ORDER BY id',
    'VALUES (-10, 1), (-9, 18), (-8, NULL::INTEGER), (-7, 1), (-6, 1)',
    'older hosts write v1 for the two registered types, while other types and explicit versions pass through');
SELECT throws_ok($$INSERT INTO outbox (event_type, event_version, payload) VALUES ('stock.transaction_booked', 0, '{}')$$,
    '23514', NULL, 'an explicitly invalid version still fails the positive-version constraint');

-- An old writer derives the version solely from NEW. Measure the reads of an indexed
-- source row plus the entire insert, including the trigger, against two outbox sizes.
INSERT INTO outbox (event_type, payload) SELECT 'fixture.scale', '{}' FROM generate_series(1, 512);
ANALYZE outbox;
SELECT pg_temp.scales_linearly('version_legacy_outbox_event',
    $$INSERT INTO outbox (event_type, payload) SELECT event_type, payload FROM outbox WHERE id = -1$$,
    $$INSERT INTO outbox (event_type, payload) SELECT 'fixture.scale', '{}' FROM outbox$$,
    'reads', 'SELECT count(*) FROM outbox', 0.5);
SELECT * FROM pg_temp.scaling_results();
SELECT is(pg_temp.read_work($$INSERT INTO outbox (event_type, payload) VALUES ('label.print_requested', '{}')$$),
    0::NUMERIC, 'a legacy label insert reads no rows to choose its version');
SELECT * FROM finish();
ROLLBACK;
