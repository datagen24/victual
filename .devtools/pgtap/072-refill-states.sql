-- @runs-as: application
BEGIN;
SELECT plan(12);

SELECT ok(NOT prosecdef AND provolatile = 's' AND proretset, 'the read is a stable invoker returning rows')
FROM pg_proc WHERE oid = 'public.refill_states(integer,date,integer[],integer,boolean)'::regprocedure;
SELECT ok(NOT has_function_privilege(:'second_login', 'public.refill_states(integer,date,integer[],integer,boolean)', 'EXECUTE'),
	'an unrelated login cannot execute the read');

INSERT INTO users (id, username, password) VALUES
	(98601, 'refill-states-owner', 'fixture'), (98602, 'refill-states-reader', 'fixture'), (98603, 'refill-states-admin', 'fixture');
INSERT INTO user_permissions (user_id, permission_id) SELECT 98603, id FROM permission_hierarchy WHERE name = 'ADMIN';
INSERT INTO consumption_recipes (id, owner_user_id, name) VALUES
	(98601, 98601, 'Shared due'), (98602, 98602, 'Owned order'), (98603, 98601, 'Hidden order'),
	(98604, 98601, 'Absent from candidates'), (98605, 98601, 'Shared approaching');
INSERT INTO consumption_recipe_shares (recipe_id, user_id) VALUES (98601, 98602), (98604, 98602), (98605, 98602);
INSERT INTO consumption_refill_fills (id, recipe_id, filled_on, supplied_days) VALUES
	(98601, 98601, '2028-01-02', 30), (98602, 98601, '2028-01-02', 100),
	(98603, 98601, '2028-02-20', 40), (98604, 98604, '2028-01-02', 30), (98605, 98605, '2028-02-01', NULL);
UPDATE consumption_refill_fills SET voided_at = now(), void_reason = 'fixture' WHERE id = 98603;
INSERT INTO consumption_refill_settings (recipe_id, rule_kind, rule_parameter, warning_lead_days) VALUES
	(98601, 'fraction_elapsed', 58, NULL), (98605, 'fixed_interval', 60, 2);
-- A direct writer left a live date for an older fill of the same recipe.
INSERT INTO consumption_refill_dates (recipe_id, fill_id, reorder_on) VALUES
	(98601, 98601, '2028-02-28'), (98605, 98605, '2028-03-01');
INSERT INTO consumption_refill_orders (recipe_id, ordered_on) VALUES (98602, '2028-03-02'), (98603, 'infinity');

SELECT results_eq(
	$$SELECT recipe_id, candidate_position FROM refill_states(98602, '2028-02-29', ARRAY[98603,98602,98601,98605], 10, false)
		ORDER BY candidate_position$$,
	$$VALUES (98602,2::bigint), (98601,3::bigint), (98605,4::bigint)$$,
	'only owned or shared locked ids are read, in the caller-supplied order');
SELECT is_empty($$SELECT * FROM refill_states(98603, '2028-02-29', ARRAY[98601,98602,98603,98604,98605], 7, false)$$,
	'an administrator without shares sees no recipe');
SELECT is_empty($$SELECT * FROM refill_states(98601, '2028-02-29', ARRAY[]::integer[], 7, true)$$,
	'an empty candidate set cannot raise a notice');
SELECT results_eq(
	$$SELECT fill_id, supplied_days, explicit_date, lead_days, reorder_date, warning_date, source, status, days_overdue
		FROM refill_states(98602, '2028-02-29', ARRAY[98601], 10, false)$$,
	$$VALUES (98602, 100, NULL::date, 10, DATE '2028-02-29', DATE '2028-02-19', 'rule:fraction_elapsed'::text, 'due'::text, 0)$$,
	'the latest unvoided fill wins a date tie and the live date of an older fill does not apply');
SELECT results_eq(
	$$SELECT supplied_days, lead_days, reorder_date, warning_date, source, status, days_overdue
		FROM refill_states(98602, '2028-02-29', ARRAY[98605], 10, true)$$,
	$$VALUES (NULL::integer, 2, DATE '2028-03-01', DATE '2028-02-28', 'explicit'::text, 'approaching'::text, NULL::integer)$$,
	'a recipe lead overrides the user lead and a current explicit date overrides a rule');
SELECT results_eq(
	$$SELECT filled_on, reason, status, days_overdue, ordered_on FROM refill_states(98602, '2028-02-29', ARRAY[98602], 10, false)$$,
	$$VALUES (NULL::date, 'no_fill'::text, 'ordered'::text, NULL::integer, DATE '2028-03-02')$$,
	'an order without a fill is ordered');
SELECT results_eq(
	$$SELECT recipe_id, include_row, check_calendar FROM refill_states(98601, '2028-02-29', ARRAY[98603], 7, true)$$,
	$$VALUES (98603, false, true)$$, 'a suppressed notice with an invalid order date still needs calendar validation');

INSERT INTO consumption_refill_acks (user_id, recipe_id, kind, reorder_date) VALUES
	(98601, 98601, 'due', '2028-02-29'), (98602, 98601, 'approaching', '2028-02-29'), (98602, 98601, 'due', '2028-02-28'),
	(98602, 98605, 'approaching', '2028-03-01');
SELECT results_eq(
	$$SELECT recipe_id FROM refill_states(98602, '2028-02-29', ARRAY[98601,98602,98603,98605], 10, true)$$,
	$$VALUES (98601)$$, 'only a matching caller, recipe, kind and date suppress a raised notice');
SELECT is_empty($$SELECT * FROM refill_states(98601, '2028-02-29', ARRAY[98601], 10, true)$$, 'the owner acknowledged the due notice');
SELECT results_eq(
	$$SELECT status, days_overdue FROM refill_states(98601, '2028-03-02', ARRAY[98601], 10, false)$$,
	$$VALUES ('due'::text, 2)$$, 'acknowledgement has no effect on a list read with a different as-of date');
SELECT * FROM finish();
ROLLBACK;
