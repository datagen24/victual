<?php

// @alters none
//
// ADR-0059 decision 2, issue 1181. A host selects the exact contract version it implements.
// A migration introducing a new version keeps the complete prior version during a rolling upgrade.
// The host treats a missing version as a deployment error before rendering a refusal.

use Victual\Services\Database\Schema\RoleNames;
use Victual\Services\DatabaseService;

$pdo = DatabaseService::GetInstance()->GetDbConnectionRaw();
$pdo->exec(<<<'SQL'
	CREATE TYPE victual_auth.domain_result AS (
		ok boolean,
		code text,
		context jsonb,
		payload jsonb
	);
	REVOKE ALL ON TYPE victual_auth.domain_result FROM PUBLIC;

	CREATE TABLE victual_auth.error_registry_versions (
		version integer PRIMARY KEY CHECK (version > 0)
	);
	CREATE TABLE victual_auth.error_registry (
		version integer NOT NULL REFERENCES victual_auth.error_registry_versions,
		code text NOT NULL CHECK (code ~ '^(VQ|VC)[A-Z0-9]{3}$'),
		error_key text NOT NULL,
		category text NOT NULL CHECK (category IN ('validation', 'integrity', 'principal')),
		http_status integer NOT NULL CHECK (http_status BETWEEN 400 AND 599),
		wire_error text,
		message_template text NOT NULL,
		context_schema jsonb NOT NULL DEFAULT '{"type":"object","properties":{},"required":[],"additionalProperties":false}'
			CHECK (jsonb_typeof(context_schema) = 'object'),
		backstop_message text,
		PRIMARY KEY (version, code),
		UNIQUE (version, error_key),
		CHECK ((category = 'principal') = (left(code, 2) = 'VC')),
		CHECK (category <> 'principal' OR (http_status IN (401, 500) AND wire_error IS NULL)),
		CHECK (category = 'validation' OR backstop_message IS NOT NULL)
	);
	CREATE TABLE victual_auth.native_error_registry (
		version integer NOT NULL,
		operation text NOT NULL,
		sqlstate text NOT NULL CHECK (sqlstate ~ '^23[A-Z0-9]{3}$'),
		code text NOT NULL,
		PRIMARY KEY (version, operation, sqlstate),
		FOREIGN KEY (version, code) REFERENCES victual_auth.error_registry
	);

	INSERT INTO victual_auth.error_registry_versions VALUES (1);

	-- Each refusal is a template with named substitutions. The two-unit and product-specific
	-- variants carry the unit names individually. The database supplies the product id as a number.
	INSERT INTO victual_auth.error_registry (version, code, error_key, category, http_status, message_template, context_schema, backstop_message)
	SELECT 1, code, error_key, 'validation', 400, 'This quantity unit conversion would make ' || subject
		|| ' too large or too small to use: every conversion factor, including one reached through other conversions, and its inverse must be between 2^-1022 and 2^1022',
		jsonb_build_object('type', 'object', 'properties', properties, 'required', required, 'additionalProperties', false),
		backstop_message
	FROM (VALUES
		('VQ952', 'conversion.range.units', 'the conversion from {from_unit} to {to_unit}',
			'{"from_unit":{"type":"string"},"to_unit":{"type":"string"}}'::jsonb, ARRAY['from_unit','to_unit'],
			'This quantity unit conversion would make a conversion factor too large or too small to use'),
		('VQ953', 'conversion.range.product_units', 'the conversion from {from_unit} to {to_unit} for product {product_id}',
			'{"from_unit":{"type":"string"},"to_unit":{"type":"string"},"product_id":{"type":"integer"}}'::jsonb, ARRAY['from_unit','to_unit','product_id'], NULL),
		('VQ954', 'conversion.range.factor', 'its own factor', '{}'::jsonb, ARRAY[]::text[], NULL),
		('VQ955', 'conversion.range.chain', 'a conversion it is chained with', '{}'::jsonb, ARRAY[]::text[], NULL)
	) AS cases(code, error_key, subject, properties, required, backstop_message);

	INSERT INTO victual_auth.error_registry (version, code, error_key, category, http_status, message_template, context_schema)
	VALUES (1, 'VQ003', 'number.non_finite', 'validation', 400, 'The {column} must be a finite number',
		'{"type":"object","properties":{"column":{"type":"string"}},"required":["column"],"additionalProperties":false}');

	INSERT INTO victual_auth.error_registry (version, code, error_key, category, http_status, wire_error, message_template) VALUES
		(1, 'VQ001', 'location.missing', 'validation', 400, NULL, 'Location does not exist'),
		(1, 'VQ002', 'location.has_stock', 'validation', 400, NULL, 'Location has stock; move or consume it before deleting the location'),
		(1, 'VQ004', 'refill.order_open', 'validation', 409, 'order_open', 'This prescription already has an open order'),
		(1, 'VQ005', 'refill.date_conflict', 'validation', 409, 'conflict', 'The explicit reorder date was changed by another request; try again');

	INSERT INTO victual_auth.error_registry (version, code, error_key, category, http_status, wire_error, message_template, backstop_message)
	SELECT 1, code, error_key, category, http_status, wire_error, message, message FROM (VALUES
		('VQ006', 'object.referenced', 'integrity', 400, NULL, 'Object is still referenced by other objects; remove those references before deleting it'),
		('VQ007', 'consumption.invalid_link', 'integrity', 422, 'invalid_link', 'That transaction cannot be linked'),
		('VQ008', 'database.rejected', 'integrity', 400, NULL, 'The database rejected this request - check that every value it carries suits the field it is for'),
		('VC001', 'principal.missing', 'principal', 500, NULL, 'The database did not accept who this request acts for'),
		('VC002', 'principal.already_established', 'principal', 500, NULL, 'The database did not accept who this request acts for'),
		('VC003', 'principal.inside_savepoint', 'principal', 500, NULL, 'The database did not accept who this request acts for'),
		('VC004', 'principal.credential_refused', 'principal', 401, NULL, 'Unauthorized'),
		('VC005', 'principal.login_refused', 'principal', 500, NULL, 'The database did not accept who this request acts for')
	) AS cases(code, error_key, category, http_status, wire_error, message);

	-- Use the specific operation when present, then '*'. A native SQLSTATE alone
	-- cannot identify a finite-number check, a particular foreign key or a refill index.
	INSERT INTO victual_auth.native_error_registry (version, operation, sqlstate, code) VALUES
		(1, '*', '23502', 'VQ008'), (1, '*', '23503', 'VQ008'), (1, '*', '23505', 'VQ008'),
		(1, '*', '23514', 'VQ008'), (1, '*', '23P01', 'VQ008'),
		(1, 'object.delete', '23503', 'VQ006'), (1, 'consumption.event.link', '23505', 'VQ007');
	SQL);

// Outside public, reapplying roles.sql does not grant table writes. The host needs only
// registry reads and use of the result type. No new privilege is needed to establish a principal.
$app = RoleNames::FromConfiguration()->Quoted('app');
$pdo->exec('GRANT SELECT ON victual_auth.error_registry_versions, victual_auth.error_registry, victual_auth.native_error_registry TO ' . $app);
$pdo->exec('GRANT USAGE ON TYPE victual_auth.domain_result TO ' . $app);
