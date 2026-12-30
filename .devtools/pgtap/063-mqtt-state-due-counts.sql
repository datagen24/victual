-- MQTT counts use local calendar dates supplied by the publisher and the product dates
-- computed by stock_current, including a parent's earliest date across its packaging.
BEGIN;
SELECT plan(8);

-- The pgTAP database includes an undated opening stock row.
DELETE FROM stock;

SELECT results_eq('SELECT * FROM mqtt_state_due_counts(''2030-01-10'', ''2030-01-13'')',
	'VALUES (0::bigint, 0::bigint)', 'Empty stock gives both sensors a zero count');

INSERT INTO products (id, name, location_id, qu_id_purchase, qu_id_stock, due_type) VALUES
	(90630, 'MQTT count parent', 2, 2, 2, 2),
	(90631, 'MQTT count undated', 2, 2, 2, 2),
	(90632, 'MQTT count today', 2, 2, 2, 2),
	(90633, 'MQTT count later', 2, 2, 2, 1);
INSERT INTO products (id, name, location_id, qu_id_purchase, qu_id_stock, due_type, parent_product_id) VALUES
	(90634, 'MQTT count child past best before', 2, 2, 2, 1, 90630),
	(90635, 'MQTT count child at cutoff', 2, 2, 2, 1, 90630);
INSERT INTO stock (product_id, location_id, amount, stock_id, best_before_date, price) VALUES
	(90630, 2, 1, 'mqtt-parent', '2030-01-11', 2.75),
	(90631, 2, 1, 'mqtt-undated', NULL, 3.25),
	(90632, 2, 1, 'mqtt-today', '2030-01-10', 1),
	(90632, 2, 1, 'mqtt-second-lot', '2030-01-13', 4),
	(90633, 2, 1, 'mqtt-later', '2030-01-14', 2),
	(90634, 2, 1, 'mqtt-past-child', '2030-01-09', 1),
	(90635, 2, 1, 'mqtt-cutoff-child', '2030-01-13', 1);

SELECT results_eq(
	$$SELECT product_id, best_before_date, due_type FROM mqtt_state_stock_dates ORDER BY product_id$$,
	$$VALUES (90630, DATE '2030-01-09', 2::smallint), (90631, NULL, 2::smallint),
		(90632, DATE '2030-01-10', 2::smallint), (90633, DATE '2030-01-14', 1::smallint),
		(90634, DATE '2030-01-09', 1::smallint), (90635, DATE '2030-01-13', 1::smallint)$$,
	'Dates roll up to the parent, with each product retaining its own due type');
SELECT results_eq(
	$$SELECT attname::text COLLATE "default" FROM pg_attribute WHERE attrelid = 'mqtt_state_stock_dates'::regclass
		AND attnum > 0 AND NOT attisdropped ORDER BY attnum$$,
	$$VALUES ('product_id'), ('best_before_date'), ('due_type')$$,
	'The projection exposes only product ID, date and due type');
SELECT results_eq('SELECT * FROM mqtt_state_due_counts(''2030-01-10'', ''2030-01-10'')',
	'VALUES (1::bigint, 1::bigint)', 'A zero-day horizon includes today and excludes past best-before dates');
SELECT results_eq('SELECT * FROM mqtt_state_due_counts(''2030-01-10'', ''2030-01-09'')',
	'VALUES (0::bigint, 1::bigint)', 'A negative horizon is empty and does not change the expired count');
SELECT ok((SELECT provolatile = 's' AND NOT prosecdef FROM pg_proc
	WHERE oid = 'mqtt_state_due_counts(date,date)'::regprocedure), 'The stable count function runs as its caller');

-- This role and its grants exist only inside this rolled-back test transaction.
SELECT 'mqtt_count_probe_' || pg_backend_pid() AS reader \gset
CREATE ROLE :"reader" NOLOGIN;
GRANT USAGE ON SCHEMA public TO :"reader";
GRANT SELECT ON mqtt_state_stock_dates TO :"reader";
GRANT EXECUTE ON FUNCTION mqtt_state_due_counts(date, date) TO :"reader";
SELECT ok(NOT has_any_column_privilege(:'reader', 'public.stock', 'SELECT')
	AND NOT has_any_column_privilege(:'reader', 'public.stock_current', 'SELECT'),
	'The fixture reader cannot read the stock ledger or its priced view');
SET LOCAL ROLE :"reader";
SELECT due_soon, expired FROM mqtt_state_due_counts('2030-01-10', '2030-01-13') \gset restricted_
RESET ROLE;
SELECT results_eq(format('SELECT %L::bigint, %L::bigint', :'restricted_due_soon', :'restricted_expired'),
	'VALUES (2::bigint, 1::bigint)', 'Reading just the projection counts both endpoints and the expired parent');

SELECT * FROM finish();
ROLLBACK;
