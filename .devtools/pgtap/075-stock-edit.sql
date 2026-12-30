-- @runs-as: application
BEGIN;
SELECT plan(12);

SELECT ok(NOT prosecdef AND provolatile = 'v' AND NOT proretset AND NOT proisstrict
	AND prorettype = 'victual_auth.domain_result'::regtype,
	'the edit is a volatile invoker accepting nullable stock fields')
FROM pg_proc WHERE oid = 'public.write_stock_edit'::regproc;
SELECT ok(NOT has_function_privilege(:'second_login', 'public.write_stock_edit'::regproc, 'EXECUTE'),
	'an unrelated login cannot execute the edit');

INSERT INTO locations (id, name, active) VALUES (98811, 'Original shelf', 1), (98812, 'Inactive shelf', 0);
INSERT INTO quantity_units (id, name, name_plural) VALUES (98811, 'Edit item', 'Edit items');
INSERT INTO products (id, name, location_id, qu_id_purchase, qu_id_stock) VALUES (98811, 'Edit product', 98811, 98811, 98811);
INSERT INTO stock (id, product_id, amount, stock_id, location_id) VALUES (-7, 98811, 2, 'imported-edit', 98811);
CREATE FUNCTION pg_temp.edit(row_id integer, location integer, price float8) RETURNS victual_auth.domain_result
LANGUAGE sql AS $$
	SELECT public.write_stock_edit(row_id, 1, price, 0, NULL, location, NULL, '2025-03-02', 1,
		'2025-03-01', 'Measured', 0.7543210987654321, 98811, 0.12345678901234568, '2025-03-02 12:23:45.123456+02');
$$;

SELECT is(to_jsonb(pg_temp.edit(-7, 98812, 1.2345678901234567)),
	'{"ok":true,"code":null,"context":{},"payload":-7}'::jsonb, 'the edit accepts an inactive location and returns the original signed id');
SELECT results_eq($$SELECT amount, price, location_id, opened_amount, opened_qu_id, opened_tare, opened_measured_at, note FROM stock WHERE id = -7$$,
	$$VALUES (1::float8, 1.2345678901234567::float8, 98812, 0.7543210987654321::float8, 98811,
	0.12345678901234568::float8, TIMESTAMPTZ '2025-03-02 10:23:45.123456+00', 'Measured'::text)$$,
	'the update preserves price, measurement precision and the supplied fields');
SELECT is(to_jsonb(pg_temp.edit(-7, 98813, NULL)), '{"ok":false,"code":"VQ001","context":{},"payload":null}'::jsonb,
	'an absent location returns the registered refusal');
SELECT results_eq($$SELECT location_id, price FROM stock WHERE id = -7$$, $$VALUES (98812, 1.2345678901234567::float8)$$,
	'the refusal leaves the location and price intact');
SELECT is(to_jsonb(pg_temp.edit(-7, NULL, NULL)), '{"ok":true,"code":null,"context":{},"payload":-7}'::jsonb,
	'an explicit null location is a valid edit');
SELECT ok((SELECT location_id IS NULL AND price IS NULL FROM stock WHERE id = -7), 'the update clears the nullable values');
SELECT throws_ok($$SELECT pg_temp.edit(-7, 98813, 'Infinity')$$, '23514', NULL, 'positive infinity fails the price check before the foreign key');
SELECT throws_ok($$SELECT pg_temp.edit(-7, 98813, '-Infinity')$$, '23514', NULL, 'negative infinity fails the price check before the foreign key');
SELECT throws_ok($$SELECT pg_temp.edit(-7, 98813, 'NaN')$$, '23514', NULL, 'NaN fails the price check before the foreign key');
SELECT throws_ok($$SELECT pg_temp.edit(98813, 98812, NULL)$$, 'P0002', NULL, 'an absent stock row is an internal failure');

SELECT * FROM finish();
ROLLBACK;
