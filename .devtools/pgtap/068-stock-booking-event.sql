BEGIN;
SELECT plan(6);
SET LOCAL TIME ZONE 'America/New_York';

INSERT INTO locations (id, name) VALUES (96800, 'Booking facts pantry');
INSERT INTO quantity_units (id, name) VALUES (96800, 'Booking facts unit');
INSERT INTO users (id, username, password) VALUES (96800, 'booking-event-facts', 'fixture');
INSERT INTO products (id, name, active, location_id, qu_id_purchase, qu_id_stock)
VALUES
	(96801, 'Booking facts parent', 1, 96800, 96800, 96800),
	(96802, 'Booking facts child', 1, 96800, 96800, 96800),
	(96803, 'Booking facts inactive', 0, 96800, 96800, 96800),
	(96804, 'Booking facts empty', 1, 96800, 96800, 96800),
	(96805, 'Booking facts unrelated', 1, 96800, 96800, 96800);
UPDATE products SET parent_product_id = 96801 WHERE id = 96802;
INSERT INTO stock (product_id, amount, stock_id, price, location_id) VALUES
	(96802, 1.5, 'facts-child', 1.875, 96800),
	(96803, 3, 'facts-inactive', 10, 96800),
	(96805, 8, 'facts-unrelated', 3, 96800);

-- Equal timestamps and nonmonotone product IDs make the booking ID tie breaker observable.
INSERT INTO stock_log (id, product_id, transaction_id, stock_id, transaction_type, amount, price,
	legacy_zero_price, undone, row_created_timestamp, location_id, user_id)
SELECT booking_id, product_id, txn, 'facts-' || booking_id, 'purchase', amount, price,
	marked, undone, TIMESTAMPTZ '2026-11-01 01:30:00.123456-04', 96800, 96800
FROM (VALUES
	(96804, 96801, 'facts', 1, 0, 1, 1),
	(96802, 96803, 'facts', 3, 9.5, 0, 0),
	(96803, 96802, 'facts', 1.5, 0, 0, 0),
	(96801, 96804, 'facts', 1, NULL, 0, 1),
	(96805, 96802, 'facts', 0.25, 2, 0, 0),
	(96806, 96805, 'other', 8, 3, 0, 0)
) AS rows(booking_id, product_id, txn, amount, price, marked, undone);

SELECT count(*) AS outbox_before FROM outbox \gset

SELECT is_empty($$SELECT * FROM stock_booking_event_facts('missing')$$, 'An absent transaction returns no facts');
SELECT results_eq(
	$$SELECT booking_id, product_id, amount, price, undone, row_created_timestamp
		FROM stock_booking_event_facts('facts') WHERE booking_id IS NOT NULL$$,
	$$VALUES (96801, 96804, 1::double precision, NULL::double precision, 1::smallint, TIMESTAMPTZ '2026-11-01 05:30:00.123456+00'),
		(96802, 96803, 3, 9.5, 0::smallint, '2026-11-01 05:30:00.123456+00'),
		(96803, 96802, 1.5, 0, 0::smallint, '2026-11-01 05:30:00.123456+00'),
		(96804, 96801, 1, NULL, 1::smallint, '2026-11-01 05:30:00.123456+00'),
		(96805, 96802, 0.25, 2, 0::smallint, '2026-11-01 05:30:00.123456+00')$$,
	'Booking ID orders tied timestamps and retains undone bookings and the known zero price');
SELECT results_eq(
	$$SELECT product_id, amount, value FROM stock_booking_event_facts('facts') WHERE booking_id IS NULL ORDER BY product_id$$,
	$$SELECT p.id, COALESCE(s.amount, 0), COALESCE(s.value, 0)
		FROM products p LEFT JOIN stock_current s ON p.id = s.product_id
		WHERE p.id BETWEEN 96801 AND 96804 ORDER BY p.id$$,
	'Each touched product has the stock_current own amount and rounded value, with zero for an absent row');
SELECT results_eq($$SELECT product_id FROM stock_booking_event_facts('facts') WHERE booking_id IS NULL OFFSET 2$$,
	$$VALUES (96804), (96803)$$, 'Inactive and empty products follow present products in first booking order');
SELECT ok((SELECT NOT prosecdef AND provolatile = 's' FROM pg_proc
	WHERE oid = 'stock_booking_event_facts(text)'::regprocedure), 'The fact reader is stable and runs with caller privileges');
SELECT is((SELECT count(*) FROM outbox), :outbox_before::bigint, 'Reading booking facts does not enqueue an event');
SELECT * FROM finish();
ROLLBACK;
