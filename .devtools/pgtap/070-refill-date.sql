-- @runs-as: application
BEGIN;
SELECT plan(12);

SELECT ok(NOT prosecdef AND provolatile = 'v' AND NOT proretset
	AND prorettype = 'victual_auth.domain_result'::regtype,
	'the operation is a volatile invoker returning one shared result')
FROM pg_proc WHERE oid = 'public.replace_refill_date(integer,integer,date)'::regprocedure;
SELECT ok(NOT has_function_privilege(:'second_login', 'public.replace_refill_date(integer,integer,date)', 'EXECUTE'),
	'an unrelated login cannot execute the operation');

INSERT INTO users (id, username, password) VALUES (98701, 'refill-date-owner', 'fixture');
INSERT INTO consumption_recipes (id, owner_user_id, name) VALUES
	(98701, 98701, 'Refill date one'), (98702, 98701, 'Refill date two');
SELECT is(to_jsonb(replace_refill_date(98701, NULL, NULL)), '{"ok":true,"code":null,"context":{},"payload":true}'::jsonb,
	'clearing a date needs no current fill');
INSERT INTO consumption_refill_fills (id, recipe_id, filled_on) VALUES (98701, 98701, '2026-03-01'), (98702, 98702, '2026-03-02');
SELECT is(to_jsonb(replace_refill_date(98701, 98701, '2026-03-01')), '{"ok":true,"code":null,"context":{},"payload":true}'::jsonb,
	'the first date may equal the fill date');
SELECT throws_ok($$INSERT INTO consumption_refill_dates (recipe_id, fill_id, reorder_on) VALUES (98701, 98701, DATE '2026-03-12')$$,
	'23505', NULL, 'the partial unique index still enforces direct writes');
SELECT is((replace_refill_date(98702, 98702, '2026-03-10')).ok, true, 'a second recipe has its own date');
SELECT is((replace_refill_date(98701, 98701, '2026-03-12')).ok, true, 'a replacement succeeds');
SELECT throws_ok($$SELECT replace_refill_date(98701, 98702, '2026-03-15')$$, '23503', NULL, 'the composite fill foreign key still enforces recipe ownership');
SELECT throws_ok($$SELECT replace_refill_date(98701, 98701, '2026-02-25')$$, '23514', NULL, 'the fill date trigger still protects direct writes');
SELECT is((replace_refill_date(98701, NULL, NULL)).ok, true, 'an explicit null clears the current date');
SELECT results_eq($$SELECT reorder_on, ended_reason FROM consumption_refill_dates WHERE recipe_id = 98701 ORDER BY id$$,
	$$VALUES (DATE '2026-03-01', 'replaced'::text), (DATE '2026-03-12', 'cleared')$$,
	'the failed replacements rolled back and the two accepted dates remain in history');
SELECT results_eq($$SELECT reorder_on FROM consumption_refill_dates WHERE recipe_id = 98702 AND ended_at IS NULL$$,
	$$VALUES (DATE '2026-03-10')$$, 'the other recipe kept its date');

SELECT * FROM finish();
ROLLBACK;
