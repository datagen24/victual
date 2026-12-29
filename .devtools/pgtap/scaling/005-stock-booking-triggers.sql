-- The triggers a stock booking or its undo fires, other than the three on stock_log that
-- 001-stock-ledger.sql covers (issues #1158 and #1159).
--
-- Each carries a trace point (ADR-0062 decision 3) and runs once for every row of a booking. They
-- read labels and print_jobs, which 001's growth step leaves alone, so every stock entry has a label
-- with print jobs here, and the growth step gives the copies theirs.
--
-- One statement fires several of them. It is registered under the name of each, and what it reads
-- bounds them all.
BEGIN;

SELECT plan(14);

\ir ../lib/scaling.sql

-- A label for every stock entry without one, three jobs for each, and a closed retirement from
-- before.
CREATE FUNCTION pg_temp.label_the_stock() RETURNS VOID LANGUAGE plpgsql AS $$
BEGIN
	INSERT INTO labels (uid, kind, target_id)
	SELECT '9' || lpad(s.id::TEXT, 12, '0'), 'stock_entry', s.id FROM stock s
	WHERE NOT EXISTS (SELECT 1 FROM labels l WHERE l.kind = 'stock_entry' AND l.target_id = s.id AND l.retired_at IS NULL);
	WITH wanted AS (
		SELECT l.uid || '-' || n AS uid FROM labels l CROSS JOIN generate_series(1, 3) n
		WHERE NOT EXISTS (SELECT 1 FROM print_jobs j WHERE j.label_uid = l.uid)
	), queued AS (
		INSERT INTO outbox (event_type, payload) SELECT 'label.print_requested', uid FROM wanted RETURNING id, payload AS uid
	)
	INSERT INTO print_jobs (outbox_id, printer_id, label_uid) SELECT id, 9901, split_part(uid, '-', 1) FROM queued;
	INSERT INTO stock_label_retirements (label_uid, retired_at, snapshot, cause, outcome, reason, closed_at)
	SELECT l.uid, now(), '{}', 'legacy', 'declined', 'legacy', now()
	FROM labels l WHERE NOT EXISTS (SELECT 1 FROM stock_label_retirements r WHERE r.label_uid = l.uid);
END
$$;
CREATE FUNCTION pg_temp.double_labelled_ledger() RETURNS VOID LANGUAGE plpgsql AS $$
BEGIN
	PERFORM pg_temp.double_stock_ledger();
	PERFORM pg_temp.label_the_stock();
END
$$;

SELECT pg_temp.label_the_stock();
ANALYZE labels;
ANALYZE print_jobs;
ANALYZE stock_label_retirements;

-- The product with the most bookings, and one of its stock entries.
CREATE TEMP TABLE probe AS
SELECT s.id, s.product_id, s.amount, s.stock_id, '9' || lpad(s.id::TEXT, 12, '0') AS uid
FROM stock s JOIN stock_log l ON l.product_id = s.product_id
GROUP BY s.id ORDER BY COUNT(*) DESC, s.id LIMIT 1;

-- An entry consumed by a booking that can still be undone, which leaves an open retirement.
INSERT INTO stock (product_id, amount, stock_id, best_before_date, purchased_date)
SELECT product_id, 1, 'scaling-consumed', DATE '2026-06-01', DATE '2026-01-01' FROM probe;
SELECT pg_temp.label_the_stock();
SELECT set_config('victual.label_revival_window_seconds', '3600', true) \g /dev/null
WITH booking AS (
	INSERT INTO stock_log (product_id, amount, stock_id, stock_row_id, transaction_type, user_id, purchased_date, best_before_date)
	SELECT product_id, -1, stock_id, id, 'consume', 1, purchased_date, best_before_date FROM stock WHERE stock_id = 'scaling-consumed'
	RETURNING id
) SELECT set_config('victual.retiring_booking_id', id::TEXT, true) FROM booking \g /dev/null
DELETE FROM stock WHERE stock_id = 'scaling-consumed';

SELECT ok((SELECT COUNT(*) FROM stock) >= 50 AND (SELECT COUNT(*) FROM labels) >= 50, 'fixture: at least 50 labelled stock entries');
SELECT is((SELECT COUNT(*)::INTEGER FROM stock_label_retirements WHERE outcome IS NULL), 1, 'fixture: a retirement that is still open');

-- The probe's own consumption, proven as StockService proves it, so that the trigger looks the booking up.
CREATE TEMP TABLE probe_booking AS
WITH booking AS (
	INSERT INTO stock_log (product_id, amount, stock_id, stock_row_id, transaction_type, user_id)
	SELECT product_id, -amount, stock_id, id, 'consume', 1 FROM probe RETURNING id
) SELECT id FROM booking;
SELECT set_config('victual.retiring_booking_id', id::TEXT, true) FROM probe_booking \g /dev/null

SELECT pg_temp.scales_linearly('trg_stock_next_use_ins',
	format($$INSERT INTO stock_next_use (product_id, amount, stock_id, best_before_date, purchased_date, price, open)
		VALUES (%s, 1, 'scaling-probe', DATE '2026-06-01', DATE '2026-01-01', 2.5, 0)$$, product_id),
	grow => 'SELECT pg_temp.double_labelled_ledger()', measure => 'reads', size_query => 'SELECT COUNT(*) FROM stock') FROM probe;
SELECT pg_temp.scales_linearly('trg_set_products_default_location_if_empty_stock',
	format($$INSERT INTO stock (product_id, amount, stock_id, best_before_date, purchased_date)
		VALUES (%s, 1, 'scaling-probe', DATE '2026-06-01', DATE '2026-01-01')$$, product_id),
	grow => 'SELECT pg_temp.double_labelled_ledger()', measure => 'reads', size_query => 'SELECT COUNT(*) FROM stock') FROM probe;
SELECT pg_temp.scales_linearly('trg_prevent_adding_no_own_stock_products_to_stock',
	format($$INSERT INTO stock (product_id, amount, stock_id, best_before_date, purchased_date)
		VALUES (%s, 1, 'scaling-probe', DATE '2026-06-01', DATE '2026-01-01')$$, product_id),
	grow => 'SELECT pg_temp.double_labelled_ledger()', measure => 'reads', size_query => 'SELECT COUNT(*) FROM stock') FROM probe;
SELECT pg_temp.scales_linearly('trg_set_products_default_location_if_empty_stock_log',
	format($$INSERT INTO stock_log (product_id, amount, stock_id, transaction_type, price, purchased_date, best_before_date, user_id)
		VALUES (%s, 1, 'scaling-probe', 'purchase', 2.5, DATE '2026-01-01', DATE '2026-06-01', 1)$$, product_id),
	grow => 'SELECT pg_temp.double_labelled_ledger()', measure => 'reads', size_query => 'SELECT COUNT(*) FROM stock') FROM probe;
SELECT pg_temp.scales_linearly('trg_stock_next_use_upd',
	format('UPDATE stock_next_use SET amount = amount + 1 WHERE id = %s', id),
	grow => 'SELECT pg_temp.double_labelled_ledger()', measure => 'reads', size_query => 'SELECT COUNT(*) FROM stock') FROM probe;
SELECT pg_temp.scales_linearly('trg_stock_next_use_del',
	format('DELETE FROM stock_next_use WHERE id = %s', id),
	grow => 'SELECT pg_temp.double_labelled_ledger()', measure => 'reads', size_query => 'SELECT COUNT(*) FROM stock') FROM probe;
SELECT pg_temp.scales_linearly('retire_stock_entry_labels',
	format('DELETE FROM stock WHERE id = %s', id),
	grow => 'SELECT pg_temp.double_labelled_ledger()', measure => 'reads', size_query => 'SELECT COUNT(*) FROM stock') FROM probe;
SELECT pg_temp.scales_linearly('record_stock_label_retirement',
	format($$UPDATE labels SET retired_at = now(), target_id = NULL,
		retirement_snapshot = jsonb_build_object('id', %s, 'amount', %s) WHERE uid = %L$$, id, amount, uid),
	grow => 'SELECT pg_temp.double_labelled_ledger()', measure => 'reads', size_query => 'SELECT COUNT(*) FROM stock') FROM probe;
SELECT pg_temp.scales_linearly('guard_stock_label_retirement_history',
	$$UPDATE stock_label_retirements SET outcome = 'declined', reason = 'expired', closed_at = now()
		WHERE id = (SELECT id FROM stock_label_retirements WHERE outcome IS NULL)$$,
	grow => 'SELECT pg_temp.double_labelled_ledger()', measure => 'reads', size_query => 'SELECT COUNT(*) FROM stock');

-- Negative control: a delete that compared the labels with each other would exceed the bound.
SELECT pg_temp.exceeds_bound('Negative control: every label against every other', 'SELECT COUNT(*) FROM labels a JOIN labels b ON a.kind = b.kind',
	grow => 'SELECT pg_temp.double_labelled_ledger()', size_query => 'SELECT COUNT(*) FROM stock');
SELECT * FROM pg_temp.scaling_results();

-- The delete does what is measured above: it retires the label, cancels its jobs and proves the booking.
DELETE FROM stock WHERE id = (SELECT id FROM probe);
SELECT is((SELECT COUNT(*)::INTEGER FROM print_jobs WHERE label_uid = (SELECT uid FROM probe) AND cancelled_at IS NOT NULL), 3, 'fixture: the delete cancels the jobs of its label');
SELECT is((SELECT cause FROM stock_label_retirements WHERE label_uid = (SELECT uid FROM probe) AND outcome IS NULL), 'consumption', 'fixture: and finds the booking that caused it');

SELECT * FROM finish();
ROLLBACK;
