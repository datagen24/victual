BEGIN;
\ir ../lib/scaling.sql
SELECT plan(3);

INSERT INTO locations (id, name) VALUES (910000, 'Booking scaling pantry');
INSERT INTO quantity_units (id, name) VALUES (910000, 'Booking scaling unit');
INSERT INTO users (id, username, password) VALUES (910000, 'booking-event-scaling', 'fixture');

-- Add unrelated products, current entries and ledger transactions at both sizes.
-- Only the first two products belong to the measured transaction.
CREATE FUNCTION pg_temp.add_event_history(first_id integer, last_id integer) RETURNS void
LANGUAGE sql AS $$
	INSERT INTO products (id, name, location_id, qu_id_purchase, qu_id_stock, qu_id_consume, qu_id_price, parent_product_id)
	SELECT i, 'Booking scaling ' || i, 910000, 910000, 910000, 910000, 910000, CASE WHEN i = 910002 THEN 910001 END
	FROM generate_series(first_id, last_id) i;
	INSERT INTO stock (product_id, amount, price, location_id, stock_id)
	SELECT i, 1, 2, 910000, 'booking-scaling-' || i FROM generate_series(first_id, last_id) i;
	INSERT INTO stock_log (product_id, amount, price, location_id, stock_id, user_id, transaction_type, transaction_id)
	SELECT i, 1, 2, 910000, 'booking-scaling-' || i, 910000, 'purchase',
		CASE WHEN i <= 910002 THEN 'booking-scaling-target' ELSE 'booking-scaling-' || i END
	FROM generate_series(first_id, last_id) i;
	ANALYZE products;
	ANALYZE stock;
	ANALYZE stock_log;
$$;
SELECT pg_temp.add_event_history(910001, 910512);

SELECT is((SELECT count(*) FROM stock_booking_event_facts('booking-scaling-target') WHERE booking_id IS NULL), 2::bigint,
	'The fixed transaction touches both the parent and its child');
SELECT pg_temp.scales_linearly('stock_booking_event_facts',
	$$SELECT * FROM stock_booking_event_facts('booking-scaling-target') UNION ALL SELECT * FROM stock_booking_event_facts('booking-scaling-missing')$$,
	grow => 'SELECT pg_temp.add_event_history(910513, 911024)', measure => 'reads',
	size_query => 'SELECT count(*) FROM products', max_exponent => 0.5);
SELECT pg_temp.exceeds_bound('Negative control: the previous full stock_current scan',
	'SELECT product_id, amount, value FROM stock_current',
	grow => 'SELECT pg_temp.add_event_history(910513, 911024)', measure => 'reads',
	size_query => 'SELECT count(*) FROM products', min_exponent => 0.5);
SELECT * FROM pg_temp.scaling_results();
SELECT * FROM finish();
ROLLBACK;
