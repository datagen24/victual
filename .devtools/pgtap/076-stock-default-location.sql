-- @runs-as: application
BEGIN;
SELECT plan(13);

SELECT ok(NOT prosecdef AND provolatile = 'v' AND NOT proretset AND NOT proisstrict
	AND prorettype = 'victual_auth.domain_result'::regtype,
	'the stock insert is a volatile invoker accepting nullable snapshot fields')
FROM pg_proc WHERE oid = 'public.insert_stock_at_default'::regproc;
SELECT ok(NOT has_function_privilege(:'second_login', 'public.insert_stock_at_default'::regproc, 'EXECUTE'),
	'an unrelated login cannot call the stock insert');

INSERT INTO locations (id, name, active) VALUES (98811, 'Current default', 1), (-7, 'Inactive default', 0), (0, 'Default zero', 1);
INSERT INTO quantity_units (id, name, name_plural) VALUES (98811, 'Default item', 'Default items');
INSERT INTO shopping_locations (id, name) VALUES (98811, 'Default shop');
INSERT INTO products (id, name, location_id, qu_id_purchase, qu_id_stock) VALUES (98811, 'Default product', 98811, 98811, 98811);

SELECT to_jsonb(public.insert_stock_at_default(98811, 1, '2035-04-07', '2035-03-01', 'opened-default',
	0.12345678901234568, 0, 98811, 'Opening snapshot', 1, '2035-03-02',
	0.9876543210987654, 98811, 0.11234567890123456, '2035-03-02 13:45:56.123456+03')) AS inserted \gset
SELECT is(:'inserted'::jsonb, jsonb_build_object('ok', true, 'code', NULL, 'context', '{}'::jsonb,
	'payload', (SELECT id FROM stock WHERE stock_id = 'opened-default' AND id > 0)),
	'the operation returns the generated id of its stock row');
SELECT results_eq($$SELECT product_id, amount, best_before_date, purchased_date, price, legacy_zero_price,
	location_id, shopping_location_id, note, open, opened_date, opened_amount, opened_qu_id, opened_tare, opened_measured_at
	FROM stock WHERE stock_id = 'opened-default'$$,
	$$VALUES (98811, 1::float8, DATE '2035-04-07', DATE '2035-03-01', 0.12345678901234568::float8, 0::smallint,
	98811, 98811, 'Opening snapshot'::text, 1::smallint, DATE '2035-03-02', 0.9876543210987654::float8,
	98811, 0.11234567890123456::float8, TIMESTAMPTZ '2035-03-02 10:45:56.123456+00')$$,
	'the stock row retains the snapshot, including the measurement instant and precision');

CREATE FUNCTION pg_temp.restore(product integer, qty float8, opened integer, measured float8, unit integer)
RETURNS victual_auth.domain_result LANGUAGE sql AS $$
	SELECT public.insert_stock_at_default(product, qty, NULL, NULL, 'restore-default', 0, 1, NULL,
		NULL, opened, NULL, measured, unit, NULL, NULL);
$$;

UPDATE products SET location_id = -7 WHERE id = 98811;
SELECT (pg_temp.restore(98811, 2, 0, NULL, NULL)).payload::integer AS inactive_id \gset
SELECT results_eq(format('SELECT location_id, amount, price, legacy_zero_price, purchased_date FROM stock WHERE id = %s', :inactive_id),
	$$VALUES (-7, 2::float8, 0::float8, 1::smallint, NULL::date)$$,
	'the restored row accepts an inactive negative location id, a legacy zero price and an absent date');
UPDATE products SET location_id = 0 WHERE id = 98811;
SELECT (pg_temp.restore(98811, 1, 0, NULL, NULL)).payload::integer AS zero_id \gset
SELECT is((SELECT location_id FROM stock WHERE id = :zero_id), 0, 'zero is a stored location id');
SELECT (pg_temp.restore(98812, 1, 0, NULL, NULL)).payload::integer AS no_product_id \gset
SELECT ok(EXISTS (SELECT 1 FROM stock WHERE id = :no_product_id AND product_id = 98812 AND location_id IS NULL),
	'a missing product leaves the new stock location null as the insert trigger does');

SELECT throws_ok($$SELECT pg_temp.restore(98811, -1, 0, NULL, NULL)$$, '23514', NULL, 'a negative restored amount reaches the stock CHECK');
SELECT throws_ok($$SELECT pg_temp.restore(98811, 1, 1, 0.5, NULL)$$, '23514', NULL, 'a measured amount without a unit reaches the stock CHECK');
SELECT throws_ok($$SELECT pg_temp.restore(98811, 1, 1, NULL, 2)$$, '23514', NULL, 'a measured unit without an amount reaches the stock CHECK');
SELECT throws_ok($$SELECT pg_temp.restore(98811, 1, 0, 0.5, 2)$$, '23514', NULL, 'a measurement on a closed unit reaches the stock CHECK');
SELECT throws_ok($$SELECT pg_temp.restore(98811, 1.00000000001, 1, 0.5, 2)$$, '23514', NULL, 'a measured quantity must be exactly one');
SELECT is((SELECT count(*) FROM stock WHERE stock_id = 'restore-default'), 3::bigint,
	'the malformed snapshots leave no stock rows');

SELECT * FROM finish();
ROLLBACK;
