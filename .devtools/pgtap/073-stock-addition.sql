-- @runs-as: application
BEGIN;
SELECT plan(9);

SELECT ok(NOT prosecdef AND provolatile = 'v' AND NOT proretset AND NOT proisstrict
	AND prorettype = 'victual_auth.domain_result'::regtype,
	'the insert is a volatile invoker and accepts nullable booking fields')
FROM pg_proc WHERE oid = 'public.insert_stock_addition(integer,double precision,date,date,text,double precision,integer,integer,text)'::regprocedure;
SELECT ok(NOT has_function_privilege(:'second_login',
	'public.insert_stock_addition(integer,double precision,date,date,text,double precision,integer,integer,text)', 'EXECUTE'),
	'an unrelated login cannot call the insert');

INSERT INTO locations (id, name, active) VALUES (98801, 'Explicit destination', 1), (98802, 'Inactive default', 0);
INSERT INTO quantity_units (id, name, name_plural) VALUES (98801, 'Addition item', 'Addition items');
INSERT INTO products (id, name, location_id, qu_id_purchase, qu_id_stock) VALUES (98801, 'Addition product', 98802, 98801, 98801);

SELECT to_jsonb(public.insert_stock_addition(98801, 2.25, '2035-01-01', '2026-01-01', 'addition-explicit', 3.75, 98801, NULL, 'fixture note')) AS added \gset
SELECT is(:'added'::jsonb, jsonb_build_object('ok', true, 'code', NULL, 'context', '{}'::jsonb,
	'payload', (SELECT id FROM stock WHERE stock_id = 'addition-explicit')), 'the payload is the inserted row id');
SELECT results_eq($$SELECT product_id, amount, best_before_date, purchased_date, price, location_id, shopping_location_id, note
	FROM stock WHERE stock_id = 'addition-explicit'$$,
	$$VALUES (98801, 2.25::float8, DATE '2035-01-01', DATE '2026-01-01', 3.75::float8, 98801, NULL::integer, 'fixture note'::text)$$,
	'the insert keeps the supplied stock fields');
SELECT is((public.insert_stock_addition(98801, 1, NULL, NULL, 'addition-default', NULL, NULL, NULL, NULL)).ok, true,
	'the product default need not be active');
SELECT results_eq($$SELECT location_id, purchased_date, price FROM stock WHERE stock_id = 'addition-default'$$,
	$$VALUES (98802, NULL::date, NULL::float8)$$, 'the omitted location uses the default and explicit NULL fields stay null');
SELECT is(to_jsonb(public.insert_stock_addition(98801, 1, NULL, NULL, 'addition-refused', NULL, 98803, NULL, NULL)),
	'{"ok":false,"code":"VQ001","context":{},"payload":null}'::jsonb, 'a missing destination returns VQ001');
SELECT is_empty($$SELECT 1 FROM stock WHERE stock_id = 'addition-refused'$$, 'the refusal inserted no stock');
SELECT throws_ok($$INSERT INTO stock (product_id, amount, stock_id, location_id) VALUES (98801, 1, 'native-backstop', 98803)$$,
	'23503', NULL, 'the foreign key still protects direct writes');

SELECT * FROM finish();
ROLLBACK;
