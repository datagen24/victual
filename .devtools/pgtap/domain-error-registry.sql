-- Migration 0330. The catalogue fixtures roll back together with the simulated upgrade.
BEGIN;
SELECT plan(13);

SELECT is(to_jsonb(ROW(false, 'VQ952', '{"from_unit":"Cup","to_unit":"Tray"}'::jsonb, NULL)::victual_auth.domain_result),
	'{"ok":false,"code":"VQ952","context":{"from_unit":"Cup","to_unit":"Tray"},"payload":null}'::jsonb,
	'a refusal preserves structured context and has no success payload');
SELECT is(to_jsonb(ROW(true, NULL, '{}'::jsonb, '[{"id":1}]'::jsonb)::victual_auth.domain_result),
	'{"ok":true,"code":null,"context":{},"payload":[{"id":1}]}'::jsonb,
	'the same composite type carries a success payload');

SELECT set_eq($$SELECT code, error_key, category, http_status, wire_error, message_template
	FROM victual_auth.error_registry WHERE version = 1 AND code < 'VQ900'$$,
	$$VALUES
		('VC001', 'principal.missing', 'principal', 500, NULL, 'The database did not accept who this request acts for'),
		('VC002', 'principal.already_established', 'principal', 500, NULL, 'The database did not accept who this request acts for'),
		('VC003', 'principal.inside_savepoint', 'principal', 500, NULL, 'The database did not accept who this request acts for'),
		('VC004', 'principal.credential_refused', 'principal', 401, NULL, 'Unauthorized'),
		('VC005', 'principal.login_refused', 'principal', 500, NULL, 'The database did not accept who this request acts for'),
		('VQ001', 'location.missing', 'validation', 400, NULL, 'Location does not exist'),
		('VQ002', 'location.has_stock', 'validation', 400, NULL, 'Location has stock; move or consume it before deleting the location'),
		('VQ003', 'number.non_finite', 'validation', 400, NULL, 'The {column} must be a finite number'),
		('VQ004', 'refill.order_open', 'validation', 409, 'order_open', 'This prescription already has an open order'),
		('VQ005', 'refill.date_conflict', 'validation', 409, 'conflict', 'The explicit reorder date was changed by another request; try again'),
		('VQ006', 'object.referenced', 'integrity', 400, NULL, 'Object is still referenced by other objects; remove those references before deleting it'),
		('VQ007', 'consumption.invalid_link', 'integrity', 422, 'invalid_link', 'That transaction cannot be linked'),
		('VQ008', 'database.rejected', 'integrity', 400, NULL, 'The database rejected this request - check that every value it carries suits the field it is for')$$,
	'stable v1 keys, categories, status codes, wire errors and templates');

SELECT set_eq($$SELECT code, error_key, category, http_status, wire_error, message_template
	FROM victual_auth.error_registry WHERE version = 1 AND code >= 'VQ900'$$,
	$$SELECT code, key, 'validation'::text AS category, 400 AS http_status, NULL::text AS wire_error, 'This quantity unit conversion would make ' || subject ||
	' too large or too small to use: every conversion factor, including one reached through other conversions, and its inverse must be between 2^-1022 and 2^1022'
	FROM (VALUES ('VQ952', 'conversion.range.units', 'the conversion from {from_unit} to {to_unit}'),
	('VQ953', 'conversion.range.product_units', 'the conversion from {from_unit} to {to_unit} for product {product_id}'),
	('VQ954', 'conversion.range.factor', 'its own factor'), ('VQ955', 'conversion.range.chain', 'a conversion it is chained with')) AS c(code, key, subject)$$,
	'each conversion refusal carries the exact template for its substitutions');
SELECT is_empty($$SELECT code FROM victual_auth.error_registry WHERE version = 1
	AND context_schema IS DISTINCT FROM jsonb_build_object('type', 'object', 'additionalProperties', false,
	'properties', CASE code
		WHEN 'VQ003' THEN '{"column":{"type":"string"}}'::jsonb
		WHEN 'VQ952' THEN '{"from_unit":{"type":"string"},"to_unit":{"type":"string"}}'::jsonb
		WHEN 'VQ953' THEN '{"from_unit":{"type":"string"},"to_unit":{"type":"string"},"product_id":{"type":"integer"}}'::jsonb
		ELSE '{}'::jsonb END,
	'required', CASE code WHEN 'VQ003' THEN ARRAY['column'] WHEN 'VQ952' THEN ARRAY['from_unit','to_unit']
		WHEN 'VQ953' THEN ARRAY['from_unit','to_unit','product_id'] ELSE ARRAY[]::text[] END)$$,
	'v1 specifies all required context values, their types, and no extra fields');
SELECT is_empty($$SELECT code FROM victual_auth.error_registry WHERE version = 1
	AND backstop_message IS DISTINCT FROM CASE WHEN code = 'VQ952' THEN 'This quantity unit conversion would make a conversion factor too large or too small to use'
		WHEN category IN ('principal', 'integrity') THEN message_template END$$,
	'raised errors have fixed texts and every other refusal uses its validation template');
SELECT set_eq($$SELECT operation, sqlstate, code FROM victual_auth.native_error_registry WHERE version = 1$$,
	$$VALUES ('*','23502','VQ008'), ('*','23503','VQ008'), ('*','23505','VQ008'), ('*','23514','VQ008'), ('*','23P01','VQ008'),
		('object.delete','23503','VQ006'), ('consumption.event.link','23505','VQ007')$$,
	'generic deletions and consumption links each have an operation-specific native mapping');

SELECT role_name AS migrator FROM victual_auth.role_binding WHERE purpose = 'migrate' \gset
SET LOCAL ROLE :"migrator";
INSERT INTO victual_auth.error_registry_versions VALUES (2);
INSERT INTO victual_auth.error_registry
	SELECT 2, code, error_key, category, http_status, wire_error, message_template, context_schema, backstop_message
	FROM victual_auth.error_registry WHERE version = 1;
INSERT INTO victual_auth.native_error_registry
	SELECT 2, operation, sqlstate, code FROM victual_auth.native_error_registry WHERE version = 1;
UPDATE victual_auth.error_registry SET message_template = 'Second version' WHERE version = 2 AND code = 'VQ001';
RESET ROLE;
SELECT results_eq($$SELECT version, message_template FROM victual_auth.error_registry
	WHERE code = 'VQ001' ORDER BY version$$, $$VALUES (1, 'Location does not exist'), (2, 'Second version')$$,
	'old and new readers select their own complete contract during an upgrade');
SELECT is_empty($$SELECT version FROM victual_auth.error_registry_versions WHERE version = 3$$,
	'a host requiring an unsupported version cannot find a contract');
SELECT throws_ok($$INSERT INTO victual_auth.native_error_registry VALUES (3, '*', '23503', 'VQ006')$$,
	'23503', NULL, 'mappings in another version cannot substitute for a missing contract');
SELECT throws_ok($$INSERT INTO victual_auth.native_error_registry VALUES (2, 'another.operation', '23514', 'VQ999')$$,
	'23503', NULL, 'a mapping references a registered code in its own version');
SELECT throws_ok($$UPDATE victual_auth.error_registry SET category = 'validation' WHERE code = 'VC004'$$,
	'23514', NULL, 'a principal refusal cannot become a domain refusal');
SELECT throws_ok($$INSERT INTO victual_auth.native_error_registry VALUES (2, 'object.delete', '23503', 'VQ008')$$,
	'23505', NULL, 'one operation and SQLSTATE have a single interpretation within a version');

SELECT * FROM finish();
ROLLBACK;
