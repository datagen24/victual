-- @runs-as: application
BEGIN;
SELECT plan(11);

SELECT ok(NOT prosecdef AND provolatile = 'v' AND NOT proretset AND NOT proisstrict
	AND prorettype = 'victual_auth.domain_result'::regtype,
	'the destination write is a volatile invoker that accepts nullable booking fields')
FROM pg_proc WHERE oid = 'public.write_stock_transfer_destination(integer,integer,date,double precision)'::regprocedure;
SELECT ok(NOT has_function_privilege(:'second_login',
	'public.write_stock_transfer_destination(integer,integer,date,double precision)', 'EXECUTE'),
	'an unrelated login cannot call the transfer destination write');

INSERT INTO locations (id, name, active) VALUES (98811, 'Transfer source', 1), (98812, 'Inactive destination', 0);
INSERT INTO quantity_units (id, name, name_plural) VALUES (98811, 'Transfer item', 'Transfer items');
INSERT INTO products (id, name, location_id, qu_id_purchase, qu_id_stock) VALUES (98811, 'Transfer product', 98811, 98811, 98811);
INSERT INTO stock (id, product_id, amount, stock_id, location_id, best_before_date, purchased_date, note)
VALUES (98811, 98811, 2, 'transfer-write', 98811, '2035-01-01', NULL, 'Stock entry');
SELECT to_jsonb(public.write_stock_transfer_destination(98811, 98812, NULL, 0.25)) AS split \gset
SELECT is(:'split'::jsonb, jsonb_build_object('ok', true, 'code', NULL, 'context', '{}'::jsonb,
	'payload', (SELECT id FROM stock WHERE product_id = 98811 AND location_id = 98812)),
	'the split returns the new destination row id even when the location has become inactive');
SELECT results_eq($$SELECT amount, stock_id, purchased_date, best_before_date, note FROM stock
	WHERE product_id = 98811 AND location_id = 98812$$,
	$$VALUES (0.25::float8, 'transfer-write'::text, NULL::date, NULL::date, 'Stock entry'::text)$$,
	'the split copies the stock fields and leaves a null due date null');
SELECT is((SELECT amount FROM stock WHERE id = 98811), 2::float8, 'the caller owns the source deduction');

SELECT is(to_jsonb(public.write_stock_transfer_destination(98811, 98812, '2035-03-04', NULL)),
	'{"ok":true,"code":null,"context":{},"payload":98811}'::jsonb, 'a whole transfer returns the original row id');
SELECT results_eq($$SELECT amount, location_id, best_before_date FROM stock WHERE id = 98811$$,
	$$VALUES (2::float8, 98812, DATE '2035-03-04')$$, 'the whole entry moves in place with its new due date');
SELECT is(to_jsonb(public.write_stock_transfer_destination(98811, 98813, NULL, NULL)),
	'{"ok":false,"code":"VQ001","context":{},"payload":null}'::jsonb, 'a missing destination refuses a whole transfer');
SELECT is(to_jsonb(public.write_stock_transfer_destination(98811, 98813, NULL, 0.5)),
	'{"ok":false,"code":"VQ001","context":{},"payload":null}'::jsonb, 'a missing destination refuses a split transfer');
SELECT throws_ok($$SELECT public.write_stock_transfer_destination(98813, 98812, NULL, NULL)$$,
	'P0002', NULL, 'losing the selected source on a whole transfer is an internal failure');
SELECT throws_ok($$SELECT public.write_stock_transfer_destination(98813, 98812, NULL, 0.5)$$,
	'P0002', NULL, 'losing the selected source on a split transfer is an internal failure');

SELECT * FROM finish();
ROLLBACK;
