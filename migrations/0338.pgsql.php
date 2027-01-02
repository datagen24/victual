<?php

// @alters oauth_clients, victual_auth.oauth_scope_permissions, victual_auth.principal_context
// ADR-0063 decision 2. The database owner of establish_token must be able
// to check a registration without being able to read its encrypted token.
// The scope registry lives in victual_auth, outside the public view graph.

use Victual\Services\Database\Schema\RoleNames;
use Victual\Services\DatabaseService;

$pdo = DatabaseService::GetInstance()->GetDbConnectionRaw();
$pdo->exec(<<<'SQL'
	ALTER TABLE oauth_clients ADD COLUMN registration_active BOOLEAN
		GENERATED ALWAYS AS (freed_at IS NULL AND registration_token IS NOT NULL) STORED;

	ALTER TABLE victual_auth.principal_context ADD CONSTRAINT principal_context_token_ceiling
		CHECK (principal_type <> 'user_token' OR ceiling_kind = 'leaves');

	-- One row per atomic scope. read.all expands to the two read scopes.
	-- Each route profile has exactly the leaves that OAuthScopes::PermissionsOf
	-- allows on that route. System information uses no permission leaves.
	CREATE TABLE victual_auth.oauth_scope_permissions (
		scope_name TEXT PRIMARY KEY,
		write_scope BOOLEAN NOT NULL,
		standard TEXT[] NOT NULL,
		medications TEXT[] NOT NULL DEFAULT '{}',
		files TEXT[] NOT NULL DEFAULT '{}',
		labels TEXT[] NOT NULL DEFAULT '{}',
		CHECK (NOT 'ADMIN' = ANY(standard || medications || files || labels)),
		CHECK (array_position(standard || medications || files || labels, NULL) IS NULL)
	);

	INSERT INTO victual_auth.oauth_scope_permissions (scope_name, write_scope, standard) VALUES
		('victual:read.base', false, ARRAY[
			'STOCK_ENTRIES_READ', 'STOCK_JOURNAL_READ', 'PRODUCTS_READ', 'PRODUCT_BARCODES_READ',
			'LOCATIONS_READ', 'PRODUCT_GROUPS_READ', 'QUANTITY_UNITS_READ', 'PRODUCT_SUBSTITUTIONS_READ',
			'STORES_READ', 'STORAGE_CLASSES_READ', 'QUANTITY_UNIT_CONVERSIONS_READ',
			'PRODUCT_MINIMUM_STOCK_READ', 'MQTT_PRODUCT_ENTITIES_READ', 'STOCK_PRICES_VIEW',
			'SHOPPING_LISTS_READ', 'SHOPPING_LIST_ITEMS_READ', 'RECIPES_READ', 'RECIPE_INGREDIENTS_READ',
			'RECIPE_NESTINGS_READ', 'MEAL_PLAN_ENTRIES_READ', 'MEAL_PLAN_SECTIONS_READ', 'CHORES_READ',
			'CHORE_LOG_READ', 'TASKS_READ', 'TASK_CATEGORIES_READ', 'BATTERIES_READ',
			'BATTERY_CHARGE_CYCLES_READ', 'EQUIPMENT_READ', 'CALENDAR_VIEW', 'USERFIELDS_READ',
			'USERENTITIES_READ', 'USEROBJECTS_READ'
		]),
		('victual:read.medications', false, ARRAY[
			'CONSUMPTION_PRESETS_READ', 'CONSUMPTION_SHARES_READ', 'CONSUMPTION_REFILLS_READ',
			'CONSUMPTION_EVENTS_READ', 'CONSUMPTION_MAPPINGS_READ'
		]),
		('victual:shopping', true, ARRAY[
			'SHOPPING_LISTS_CREATE', 'SHOPPING_LISTS_UPDATE', 'SHOPPING_LISTS_DELETE',
			'SHOPPING_LIST_ITEMS_CREATE', 'SHOPPING_LIST_ITEMS_UPDATE', 'SHOPPING_LIST_ITEMS_DELETE'
		]),
		('victual:stock', true, ARRAY[
			'STOCK_PURCHASE', 'STOCK_CONSUME', 'STOCK_TRANSFER', 'STOCK_INVENTORY', 'STOCK_OPEN',
			'STOCK_ENTRIES_UPDATE', 'STOCK_BOOKINGS_UNDO'
		]),
		('victual:catalog', true, ARRAY[
			'PRODUCTS_CREATE', 'PRODUCTS_UPDATE', 'PRODUCT_BARCODES_CREATE', 'PRODUCT_BARCODES_UPDATE',
			'LOCATIONS_CREATE', 'LOCATIONS_UPDATE', 'QUANTITY_UNITS_CREATE', 'QUANTITY_UNITS_UPDATE',
			'PRODUCT_GROUPS_CREATE', 'PRODUCT_GROUPS_UPDATE', 'STORES_CREATE', 'STORES_UPDATE',
			'QUANTITY_UNIT_CONVERSIONS_CREATE', 'QUANTITY_UNIT_CONVERSIONS_UPDATE', 'STORAGE_CLASSES_CREATE',
			'STORAGE_CLASSES_UPDATE', 'PRODUCT_SUBSTITUTIONS_CREATE', 'PRODUCT_SUBSTITUTIONS_UPDATE',
			'PRODUCT_MINIMUM_STOCK_CREATE', 'PRODUCT_MINIMUM_STOCK_UPDATE', 'TASK_CATEGORIES_CREATE',
			'TASK_CATEGORIES_UPDATE', 'MEAL_PLAN_SECTIONS_CREATE', 'MEAL_PLAN_SECTIONS_UPDATE'
		]);

	UPDATE victual_auth.oauth_scope_permissions
	SET files = standard || ARRAY[
			'PRODUCT_PICTURES_READ', 'RECIPE_PICTURES_READ', 'EQUIPMENT_MANUALS_READ'
		],
		labels = ARRAY[
			'LOCATIONS_READ', 'PRODUCTS_READ', 'STOCK_ENTRIES_READ', 'RECIPES_READ', 'CHORES_READ',
			'BATTERIES_READ'
		]
	WHERE scope_name = 'victual:read.base';

	UPDATE victual_auth.oauth_scope_permissions
	SET medications = standard
	WHERE scope_name = 'victual:read.medications';
	SQL);

$auth = RoleNames::FromConfiguration()->Quoted('auth_owner');
$pdo->exec(<<<SQL
	GRANT SELECT ON victual_auth.oauth_scope_permissions TO $auth;
	GRANT SELECT (id, oauth_client_id, user_id, scope_ceiling, revoked_at) ON oauth_grants TO $auth;
	GRANT SELECT (id, client_id, registration_active) ON oauth_clients TO $auth;
	GRANT SELECT (user_id, issuer, subject) ON user_identities TO $auth;
	SQL);
