-- @runs-as: application
BEGIN;
SELECT plan(10);

SELECT ok(NOT prosecdef AND provolatile = 'v' AND NOT proretset
	AND prorettype = 'victual_auth.domain_result'::regtype,
	'the operation is a volatile invoker returning one shared result')
FROM pg_proc WHERE oid = 'public.record_refill_order(integer,date)'::regprocedure;
SELECT ok(NOT has_function_privilege(:'second_login', 'public.record_refill_order(integer,date)', 'EXECUTE'),
	'an unrelated login cannot execute the operation');

INSERT INTO users (id, username, password) VALUES (98671, 'refill-order-owner', 'fixture');
INSERT INTO consumption_recipes (id, owner_user_id, name) VALUES
	(98671, 98671, 'Refill recipe one'), (98672, 98671, 'Refill recipe two');

SELECT is(to_jsonb(record_refill_order(98671, '2026-03-10')), '{"ok":true,"code":null,"context":{},"payload":true}'::jsonb,
	'the first order succeeds');
SELECT is(to_jsonb(record_refill_order(98671, '2026-03-11')), '{"ok":false,"code":"VQ004","context":{},"payload":null}'::jsonb,
	'the open order returns VQ004');
SELECT results_eq($$SELECT ordered_on, state FROM consumption_refill_orders WHERE recipe_id = 98671$$,
	$$VALUES (DATE '2026-03-10', 'open'::text)$$, 'the refusal left the existing order alone');
SELECT is((record_refill_order(98672, '2026-03-11')).ok, true, 'a different recipe can open its own order');

UPDATE consumption_refill_orders SET state = 'cancelled', closed_at = now() WHERE recipe_id = 98671;
SELECT is((record_refill_order(98671, '2026-03-12')).ok, true, 'an order can follow a cancellation');
SELECT results_eq($$SELECT ordered_on, state FROM consumption_refill_orders WHERE recipe_id = 98671 ORDER BY id$$,
	$$VALUES (DATE '2026-03-10', 'cancelled'::text), (DATE '2026-03-12', 'open')$$, 'the order history retains the client dates');
SELECT throws_ok($$SELECT record_refill_order(-98671, '2026-03-10')$$, '23503', NULL, 'a missing recipe retains its native foreign key failure');
SELECT throws_ok($$INSERT INTO consumption_refill_orders (recipe_id, ordered_on) VALUES (98671, '2026-03-13')$$,
	'23505', NULL, 'the partial unique index still enforces direct writes');

SELECT * FROM finish();
ROLLBACK;
