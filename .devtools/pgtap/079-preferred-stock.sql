-- @runs-as: application
BEGIN;
SELECT plan(8);

SELECT ok(NOT prosecdef AND provolatile = 'v' AND NOT proretset AND NOT proisstrict
	AND prorettype = 'victual_auth.domain_result'::regtype,
	'the preferred-id insert is a volatile invoker accepting nullable snapshot fields')
FROM pg_proc WHERE oid = 'public.insert_preferred_stock_at_default'::regproc;
SELECT ok(NOT has_function_privilege(:'second_login', 'public.insert_preferred_stock_at_default'::regproc, 'EXECUTE'),
	'an unrelated login cannot call the preferred-id insert');

INSERT INTO locations (id, name, active) VALUES (98811, 'Historical default', 0);
INSERT INTO quantity_units (id, name, name_plural) VALUES (98811, 'Snapshot item', 'Snapshot items');
INSERT INTO shopping_locations (id, name) VALUES (98811, 'Snapshot shop');
INSERT INTO products (id, name, location_id, qu_id_purchase, qu_id_stock) VALUES (98811, 'Historical product', 98811, 98811, 98811);

SELECT is(to_jsonb(public.insert_preferred_stock_at_default(98812, 98811, 1, '2035-04-07', '2035-03-01',
	'preferred-snapshot', 0.12345678901234568, 0, 98811, 'Restored snapshot', 1, '2035-03-02',
	0.9876543210987654, 98811, 0.11234567890123456, '2035-03-02 13:45:56.123456+03')),
	'{"ok":true,"code":null,"context":{},"payload":true}'::jsonb, 'a free historical id returns true');
SELECT results_eq($$SELECT id, product_id, amount, best_before_date, purchased_date, stock_id, price, legacy_zero_price,
	location_id, shopping_location_id, note, open, opened_date, opened_amount, opened_qu_id, opened_tare, opened_measured_at
	FROM stock WHERE id = 98812$$,
	$$VALUES (98812, 98811, 1::float8, DATE '2035-04-07', DATE '2035-03-01', 'preferred-snapshot'::text,
	0.12345678901234568::float8, 0::smallint, 98811, 98811, 'Restored snapshot'::text, 1::smallint, DATE '2035-03-02',
	0.9876543210987654::float8, 98811, 0.11234567890123456::float8, TIMESTAMPTZ '2035-03-02 10:45:56.123456+00')$$,
	'the winner keeps the inactive default, historical id, measurement precision and instant');

CREATE FUNCTION pg_temp.restore(row_id integer, qty float8) RETURNS victual_auth.domain_result LANGUAGE sql AS $$
	SELECT public.insert_preferred_stock_at_default(row_id, 98811, qty, NULL, NULL, 'second-snapshot',
		0, 1, NULL, NULL, 0, NULL, NULL, NULL, NULL, NULL);
$$;
SELECT is(to_jsonb(pg_temp.restore(98812, 2)), '{"ok":true,"code":null,"context":{},"payload":false}'::jsonb,
	'an occupied historical id returns false so the caller can retry');
SELECT throws_ok($$SELECT pg_temp.restore(98812, -1)$$, '23514', NULL, 'an invalid snapshot fails before conflict arbitration');
SELECT is_empty($$SELECT 1 FROM stock WHERE stock_id = 'second-snapshot'$$, 'neither attempt changed the stock row');
SELECT is((SELECT stock_id FROM stock WHERE id = 98812), 'preferred-snapshot', 'the winner still owns its original id');

SELECT * FROM finish();
ROLLBACK;
