-- @runs-as: application
BEGIN;
SELECT plan(10);

SELECT ok(NOT prosecdef AND provolatile = 'v' AND NOT proretset
	AND prorettype = 'victual_auth.domain_result'::regtype,
	'the operation is a volatile invoker returning one shared result')
FROM pg_proc WHERE oid = 'public.delete_location(integer,boolean)'::regprocedure;
SELECT ok(NOT has_function_privilege(:'second_login', 'public.delete_location(integer,boolean)', 'EXECUTE'),
	'an unrelated login cannot execute the operation');

INSERT INTO locations (id, name) VALUES (98601, 'Delete test stock'), (98602, 'Delete test home'), (98603, 'Delete test unused');
INSERT INTO quantity_units (id, name, name_plural) VALUES (98601, 'Test item', 'Test items');
INSERT INTO products (id, name, location_id, qu_id_purchase, qu_id_stock) VALUES (98601, 'Delete test product', 98602, 98601, 98601);
INSERT INTO stock (product_id, amount, stock_id, location_id) VALUES (98601, 0, 'delete-test', 98601);

SELECT is(to_jsonb(delete_location(98601, false)), '{"ok":false,"code":"VQ002","context":{},"payload":null}'::jsonb,
	'a zero-amount row prevents deletion');
SELECT is(to_jsonb(delete_location(98601, true)), '{"ok":false,"code":"VQ002","context":{},"payload":null}'::jsonb,
	'stock also precedes a host mapping refusal');
SELECT is(to_jsonb(delete_location(98603, true)), '{"ok":true,"code":null,"context":{},"payload":false}'::jsonb,
	'the stock check can leave deletion to the host');
SELECT isnt_empty('SELECT 1 FROM locations WHERE id = 98603', 'the check alone kept the location');
SELECT throws_ok('SELECT delete_location(98602, false)', '23503', NULL, 'other foreign keys retain native enforcement');
SELECT is(to_jsonb(delete_location(98603, false)), '{"ok":true,"code":null,"context":{},"payload":true}'::jsonb,
	'an unused location can be deleted');
SELECT is_empty('SELECT 1 FROM locations WHERE id = 98603', 'the operation deleted the location');
SELECT throws_ok('DELETE FROM locations WHERE id = 98601', '23503', NULL, 'the stock foreign key still enforces direct deletes');

SELECT * FROM finish();
ROLLBACK;
