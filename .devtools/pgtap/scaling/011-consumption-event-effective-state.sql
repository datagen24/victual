BEGIN;
\ir ../lib/scaling.sql
SELECT plan(4);

INSERT INTO users (username, password) VALUES ('scale-event-state', 'fixture');

-- One event per generated consume transaction, including bookings reversed in the journal.
CREATE FUNCTION pg_temp.add_consumption_events() RETURNS void LANGUAGE sql AS $$
	INSERT INTO consumption_events (user_id, source_system, source_event_id, state, transaction_id, occurred_at)
	SELECT u.id, 'healthkit', 'scale-' || min(s.id), 'booked', s.transaction_id, now()
	FROM stock_log s CROSS JOIN users u
	WHERE u.username = 'scale-event-state' AND s.transaction_type = 'consume' AND s.transaction_id IS NOT NULL
		AND NOT EXISTS (SELECT FROM consumption_events e WHERE e.transaction_id = s.transaction_id)
	GROUP BY u.id, s.transaction_id;
	ANALYZE consumption_events;
$$;

SELECT pg_temp.add_consumption_events();
SELECT ok((SELECT count(*) FROM consumption_events WHERE user_id = (SELECT id FROM users WHERE username = 'scale-event-state')) > 0,
	'The generated ledger supplies consume transactions for the list');

CREATE FUNCTION pg_temp.grow_consumption_history() RETURNS void LANGUAGE plpgsql AS $$
BEGIN
	PERFORM pg_temp.double_stock_ledger();
	PERFORM pg_temp.add_consumption_events();
END;
$$;

SELECT pg_temp.scales_linearly('consumption_event_effective_state',
	format('SELECT * FROM consumption_event_effective_state(''booked'', NULL, %L)',
		(SELECT transaction_id FROM consumption_events WHERE user_id = (SELECT id FROM users WHERE username = 'scale-event-state') ORDER BY id LIMIT 1)),
	grow => 'SELECT pg_temp.grow_consumption_history()', measure => 'reads', max_exponent => 0.5);

SELECT pg_temp.scales_linearly('consumption_event_effective_state', format(
	'SELECT e.id, effective.* FROM consumption_events e
	 CROSS JOIN LATERAL consumption_event_effective_state(e.state, e.reason, e.transaction_id) effective
	 WHERE e.user_id = %s AND e.state IN (''undone'', ''booked'', ''needs_review'') AND effective_state = ''undone''
	 ORDER BY e.updated_at DESC, e.id DESC LIMIT 100', (SELECT id FROM users WHERE username = 'scale-event-state')),
	grow => 'SELECT pg_temp.grow_consumption_history()', measure => 'reads');

-- Without a state filter the date sort scans the history, but only one page reads the ledger.
SELECT pg_temp.scales_linearly('consumption_event_effective_state', format(
	'SELECT e.id, effective.* FROM
		(SELECT * FROM consumption_events WHERE user_id = %s ORDER BY updated_at DESC, id DESC LIMIT 100) e
	 CROSS JOIN LATERAL consumption_event_effective_state(e.state, e.reason, e.transaction_id) effective
	 ORDER BY e.updated_at DESC, e.id DESC LIMIT 100', (SELECT id FROM users WHERE username = 'scale-event-state')),
	grow => 'SELECT pg_temp.grow_consumption_history()', measure => 'reads');

SELECT * FROM pg_temp.scaling_results();
SELECT * FROM finish();
ROLLBACK;
