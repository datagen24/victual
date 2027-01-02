<?php

namespace Victual\Services\OAuth;

use Victual\Controllers\Users\EntityReadPolicy;
use Victual\Controllers\Users\EntityWritePolicy;
use Victual\Controllers\Users\User;

/**
 * What the bundle scopes allow (ADR-0055 decision 5, ADR-0057 decision 9, ADR-0070).
 *
 * PERMISSIONS lists the exact grants a token can use, subject to the user's own permissions.
 * OPERATIONS separately lists the writes available to tokens. This also covers routes without
 * a permission check, such as saving a personal setting. A new write stays closed to tokens
 * until it is listed.
 */
class OAuthScopes
{
	public const READ_BASE = 'victual:read.base';
	public const READ_MEDICATIONS = 'victual:read.medications';
	public const READ_ALL = 'victual:read.all';
	public const SHOPPING = 'victual:shopping';
	public const STOCK = 'victual:stock';
	public const CATALOG = 'victual:catalog';

	/** Scope => the scopes it includes. Keycloak compares names only, so Victual expands them. */
	private const INCLUDES = [self::READ_ALL => [self::READ_BASE, self::READ_MEDICATIONS]];

	/**
	 * The routes that serve medication records (ADR-0070 decision 2).
	 */
	private const MEDICATION_ROUTES = '#^/api/(consumption|refills)(/|$)#';

	// User pictures stay outside the token's grants. Userfiles check their owners.
	private const FILE_READS = [
		User::PERMISSION_PRODUCT_PICTURES_READ, User::PERMISSION_RECIPE_PICTURES_READ, User::PERMISSION_EQUIPMENT_MANUALS_READ
	];

	/** Individual reads also used to authorize the records that own userfiles. */
	private const RESOURCE_READS = [
		User::PERMISSION_STOCK_ENTRIES_READ, User::PERMISSION_STOCK_JOURNAL_READ,
		User::PERMISSION_PRODUCTS_READ, User::PERMISSION_PRODUCT_BARCODES_READ,
		User::PERMISSION_LOCATIONS_READ, User::PERMISSION_PRODUCT_GROUPS_READ,
		User::PERMISSION_QUANTITY_UNITS_READ, User::PERMISSION_PRODUCT_SUBSTITUTIONS_READ,
		User::PERMISSION_STORES_READ, User::PERMISSION_STORAGE_CLASSES_READ,
		User::PERMISSION_QUANTITY_UNIT_CONVERSIONS_READ, User::PERMISSION_PRODUCT_MINIMUM_STOCK_READ,
		User::PERMISSION_MQTT_PRODUCT_ENTITIES_READ,
		User::PERMISSION_STOCK_PRICES_VIEW,
		User::PERMISSION_SHOPPING_LISTS_READ, User::PERMISSION_SHOPPING_LIST_ITEMS_READ,
		User::PERMISSION_RECIPES_READ, User::PERMISSION_RECIPE_INGREDIENTS_READ, User::PERMISSION_RECIPE_NESTINGS_READ,
		User::PERMISSION_MEAL_PLAN_ENTRIES_READ, User::PERMISSION_MEAL_PLAN_SECTIONS_READ,
		User::PERMISSION_CHORES_READ, User::PERMISSION_CHORE_LOG_READ,
		User::PERMISSION_TASKS_READ, User::PERMISSION_TASK_CATEGORIES_READ,
		User::PERMISSION_BATTERIES_READ, User::PERMISSION_BATTERY_CHARGE_CYCLES_READ,
		User::PERMISSION_EQUIPMENT_READ,
		User::PERMISSION_CALENDAR_VIEW,
		User::PERMISSION_USERFIELDS_READ,
		User::PERMISSION_USERENTITIES_READ,
		User::PERMISSION_USEROBJECTS_READ
	];

	private const MEDICATION_READS = [
		User::PERMISSION_CONSUMPTION_PRESETS_READ, User::PERMISSION_CONSUMPTION_SHARES_READ,
		User::PERMISSION_CONSUMPTION_REFILLS_READ, User::PERMISSION_CONSUMPTION_EVENTS_READ,
		User::PERMISSION_CONSUMPTION_MAPPINGS_READ
	];

	/** Each scope names its exact permissions, including any booking actions. */
	public const PERMISSIONS = [
		self::READ_BASE => self::RESOURCE_READS,
		self::READ_MEDICATIONS => self::MEDICATION_READS,
		self::READ_ALL => [...self::RESOURCE_READS, ...self::MEDICATION_READS],
		self::SHOPPING => [
			User::PERMISSION_SHOPPING_LISTS_CREATE, User::PERMISSION_SHOPPING_LISTS_UPDATE, User::PERMISSION_SHOPPING_LISTS_DELETE,
			User::PERMISSION_SHOPPING_LIST_ITEMS_CREATE, User::PERMISSION_SHOPPING_LIST_ITEMS_UPDATE, User::PERMISSION_SHOPPING_LIST_ITEMS_DELETE
		],
		self::STOCK => [
			User::PERMISSION_STOCK_PURCHASE,
			User::PERMISSION_STOCK_CONSUME,
			User::PERMISSION_STOCK_TRANSFER,
			User::PERMISSION_STOCK_INVENTORY,
			User::PERMISSION_STOCK_OPEN,
			User::PERMISSION_STOCK_ENTRIES_UPDATE,
			User::PERMISSION_STOCK_BOOKINGS_UNDO
		],
		self::CATALOG => [
			User::PERMISSION_PRODUCTS_CREATE, User::PERMISSION_PRODUCTS_UPDATE,
			User::PERMISSION_PRODUCT_BARCODES_CREATE, User::PERMISSION_PRODUCT_BARCODES_UPDATE,
			User::PERMISSION_LOCATIONS_CREATE, User::PERMISSION_LOCATIONS_UPDATE,
			User::PERMISSION_QUANTITY_UNITS_CREATE, User::PERMISSION_QUANTITY_UNITS_UPDATE,
			User::PERMISSION_PRODUCT_GROUPS_CREATE, User::PERMISSION_PRODUCT_GROUPS_UPDATE,
			User::PERMISSION_STORES_CREATE, User::PERMISSION_STORES_UPDATE,
			User::PERMISSION_QUANTITY_UNIT_CONVERSIONS_CREATE, User::PERMISSION_QUANTITY_UNIT_CONVERSIONS_UPDATE,
			User::PERMISSION_STORAGE_CLASSES_CREATE, User::PERMISSION_STORAGE_CLASSES_UPDATE,
			User::PERMISSION_PRODUCT_SUBSTITUTIONS_CREATE, User::PERMISSION_PRODUCT_SUBSTITUTIONS_UPDATE,
			User::PERMISSION_PRODUCT_MINIMUM_STOCK_CREATE, User::PERMISSION_PRODUCT_MINIMUM_STOCK_UPDATE,
			User::PERMISSION_TASK_CATEGORIES_CREATE, User::PERMISSION_TASK_CATEGORIES_UPDATE,
			User::PERMISSION_MEAL_PLAN_SECTIONS_CREATE, User::PERMISSION_MEAL_PLAN_SECTIONS_UPDATE
		]
	];

	private const LIST_ADD = [[self::SHOPPING], [User::PERMISSION_SHOPPING_LIST_ITEMS_CREATE]];
	private const LIST_ADD_FROM_STOCK = [[self::SHOPPING, self::READ_BASE], [User::PERMISSION_SHOPPING_LIST_ITEMS_CREATE, User::PERMISSION_STOCK_ENTRIES_READ]];
	private const LIST_ADD_FROM_RECIPE = [[self::SHOPPING, self::READ_BASE], [User::PERMISSION_SHOPPING_LIST_ITEMS_CREATE, User::PERMISSION_RECIPES_READ]];
	private const LIST_REMOVE = [[self::SHOPPING], [User::PERMISSION_SHOPPING_LIST_ITEMS_DELETE]];
	private const PURCHASE = [[self::STOCK, self::READ_BASE], [User::PERMISSION_STOCK_PURCHASE, User::PERMISSION_STOCK_ENTRIES_READ]];
	private const CONSUME = [[self::STOCK, self::READ_BASE], [User::PERMISSION_STOCK_CONSUME, User::PERMISSION_STOCK_ENTRIES_READ]];
	private const TRANSFER = [[self::STOCK, self::READ_BASE], [User::PERMISSION_STOCK_TRANSFER, User::PERMISSION_STOCK_ENTRIES_READ]];
	private const INVENTORY = [[self::STOCK, self::READ_BASE], [User::PERMISSION_STOCK_INVENTORY, User::PERMISSION_STOCK_ENTRIES_READ]];
	private const OPEN = [[self::STOCK, self::READ_BASE], [User::PERMISSION_STOCK_OPEN, User::PERMISSION_STOCK_ENTRIES_READ]];
	private const UNDO = [[self::STOCK], [User::PERMISSION_STOCK_BOOKINGS_UNDO]];
	private const CORRECT = [[self::STOCK, self::READ_BASE], [User::PERMISSION_STOCK_ENTRIES_UPDATE, User::PERMISSION_STOCK_ENTRIES_READ]];

	/**
	 * Operation => the scopes it needs, all of them, and the permissions its controller checks for
	 * the write. The generic object routes are in OBJECT_WRITES.
	 *
	 * The external barcode lookup is a GET that calls an outside service and can create a product,
	 * so it needs the scope that creates products, as a read-only key is refused it.
	 */
	public const OPERATIONS = [
		'POST /api/stock/shoppinglist/add-product' => self::LIST_ADD,
		'POST /api/stock/shoppinglist/add-missing-products' => self::LIST_ADD_FROM_STOCK,
		'POST /api/stock/shoppinglist/add-overdue-products' => self::LIST_ADD,
		'POST /api/stock/shoppinglist/add-expired-products' => self::LIST_ADD,
		'POST /api/stock/shoppinglist/clear' => self::LIST_REMOVE,
		'POST /api/stock/shoppinglist/remove-product' => self::LIST_REMOVE,
		'POST /api/recipes/{recipeId}/add-not-fulfilled-products-to-shoppinglist' => self::LIST_ADD_FROM_RECIPE,
		'POST /api/stock/products/{productId}/add' => self::PURCHASE,
		'POST /api/stock/products/by-barcode/{barcode}/add' => self::PURCHASE,
		'POST /api/stock/products/{productId}/consume' => self::CONSUME,
		'POST /api/stock/products/by-barcode/{barcode}/consume' => self::CONSUME,
		'POST /api/stock/products/{productId}/transfer' => self::TRANSFER,
		'POST /api/stock/products/by-barcode/{barcode}/transfer' => self::TRANSFER,
		'POST /api/stock/products/{productId}/inventory' => self::INVENTORY,
		'POST /api/stock/products/by-barcode/{barcode}/inventory' => self::INVENTORY,
		'POST /api/stock/products/{productId}/open' => self::OPEN,
		'POST /api/stock/products/by-barcode/{barcode}/open' => self::OPEN,
		'PUT /api/stock/entry/{entryId}' => self::CORRECT,
		'POST /api/stock/bookings/{bookingId}/undo' => self::UNDO,
		'POST /api/stock/transactions/{transactionId}/undo' => self::UNDO,
		'GET /api/stock/barcodes/external-lookup/{barcode}' => [[self::CATALOG, self::READ_BASE], [User::PERMISSION_PRODUCTS_READ]]
	];

	private const CATALOG_WRITES = ['POST' => self::CATALOG, 'PUT' => self::CATALOG];
	private const SHOPPING_WRITES = ['POST' => self::SHOPPING, 'PUT' => self::SHOPPING, 'DELETE' => self::SHOPPING];

	/** Explicit allow-list. Catalog consent never covers deletion or a new entity by default. */
	public const OBJECT_WRITES = [
		'shopping_list' => self::SHOPPING_WRITES,
		'shopping_lists' => self::SHOPPING_WRITES,
		'products' => self::CATALOG_WRITES,
		'product_barcodes' => self::CATALOG_WRITES,
		'locations' => self::CATALOG_WRITES,
		'quantity_units' => self::CATALOG_WRITES,
		'product_groups' => self::CATALOG_WRITES,
		'shopping_locations' => self::CATALOG_WRITES,
		'quantity_unit_conversions' => self::CATALOG_WRITES,
		'storage_classes' => self::CATALOG_WRITES,
		'product_substitutions' => self::CATALOG_WRITES,
		'product_location_min_stock' => self::CATALOG_WRITES,
		'task_categories' => self::CATALOG_WRITES,
		'meal_plan_sections' => self::CATALOG_WRITES,
	];

	/** Workload reads require an explicit route and a resource with a catalog read gate.
	 * Keep user-owned records, booking actions and every administration operation out.
	 * The label routes check their dedicated machine permissions separately.
	 */
	public static function AllowsServiceRead(string $method, string $pattern, ?string $entity): bool
	{
		return in_array($method, ['GET', 'HEAD'], true)
			&& in_array($pattern, ['/api/objects/{entity}', '/api/objects/{entity}/{objectId}'], true)
			&& in_array($entity, ['locations', 'products', 'product_groups', 'product_barcodes', 'quantity_units',
				'shopping_locations', 'storage_classes', 'quantity_unit_conversions', 'product_substitutions', 'product_location_min_stock'], true)
			&& isset(EntityReadPolicy::PERMISSIONS[$entity]);
	}

	/** Reads a token may make whatever its scopes are: they tell the caller about itself. */
	public const READS_WITHOUT_SCOPE = ['/api/user', '/api/user/capabilities'];

	/**
	 * Reads no token may make: the calendar link returns a key that outlives the token, the
	 * thermal print drives a printer. Tokens cannot read users, roles, permission sources, groups, API keys, account links, connected
	 * apps, the sign-in requirement or the authentication audit (ADR-0055 decision 5, ADR-0067 decision 8).
	 */
	public const READS_REFUSED = ['/api/calendar/ical/sharing-link', '/api/print/shoppinglist/thermal', '/api/auth-audit', '/api/users/{userId}/identities', '/api/user/connected-apps', '/api/oauth/login-requirement',
		'/api/users', '/api/users/{userId}/permissions', '/api/users/{userId}/roles', '/api/roles', '/api/roles/{roleId}/permissions',
		'/api/groups', '/api/groups/{groupId}', '/api/service-accounts', '/api/permission-sources/{kind}/{id}'];

	private const STOCK_OVERVIEW = [User::PERMISSION_STOCK_ENTRIES_READ, User::PERMISSION_PRODUCTS_READ];
	private const FULFILLMENT = [User::PERMISSION_RECIPES_READ, User::PERMISSION_RECIPE_INGREDIENTS_READ, User::PERMISSION_RECIPE_NESTINGS_READ];

	/** Required reads for scope challenges. The controllers still enforce these on every request. */
	public const HOUSEHOLD_READS = [
		'/api/stock' => self::STOCK_OVERVIEW,
		'/api/stock/volatile' => self::STOCK_OVERVIEW,
		'/api/stock/entry/{entryId}' => [User::PERMISSION_STOCK_ENTRIES_READ],
		'/api/stock/products/{productId}' => EntityReadPolicy::PRODUCT_DETAILS_READS,
		'/api/stock/products/by-barcode/{barcode}' => EntityReadPolicy::PRODUCT_DETAILS_READS,
		'/api/stock/products/{productId}/entries' => [User::PERMISSION_STOCK_ENTRIES_READ],
		'/api/stock/products/{productId}/locations' => [User::PERMISSION_STOCK_ENTRIES_READ],
		'/api/stock/products/{productId}/price-history' => [User::PERMISSION_STOCK_JOURNAL_READ, User::PERMISSION_STORES_READ, User::PERMISSION_STOCK_PRICES_VIEW],
		'/api/stock/locations/{locationId}/entries' => [User::PERMISSION_STOCK_ENTRIES_READ],
		'/api/stock/bookings/{bookingId}' => [User::PERMISSION_STOCK_JOURNAL_READ],
		'/api/stock/transactions/{transactionId}' => [User::PERMISSION_STOCK_JOURNAL_READ],
		'/api/recipes/fulfillment' => self::FULFILLMENT,
		'/api/recipes/{recipeId}/fulfillment' => self::FULFILLMENT,
		'/api/chores' => [User::PERMISSION_CHORES_READ],
		'/api/chores/{choreId}' => [User::PERMISSION_CHORES_READ],
		'/api/tasks' => [User::PERMISSION_TASKS_READ, User::PERMISSION_TASK_CATEGORIES_READ],
		'/api/batteries' => [User::PERMISSION_BATTERIES_READ],
		'/api/batteries/{batteryId}' => [User::PERMISSION_BATTERIES_READ],
		'/api/calendar/ical' => [User::PERMISSION_CALENDAR_VIEW],
	];

	private const ENTITIES_REFUSED = ['api_keys'];

	/**
	 * The scopes among $names that Victual defines. An access token also carries scopes of the
	 * authorization server, such as openid and the one that names its grant slot.
	 *
	 * @param string[] $names
	 * @return string[] In the order of PERMISSIONS
	 */
	public static function Known(array $names): array
	{
		return array_values(array_intersect(array_keys(self::PERMISSIONS), $names));
	}

	/**
	 * The scopes a set satisfies: its own and those they include.
	 *
	 * @param string[] $scopes
	 * @return string[]
	 */
	public static function Expand(array $scopes): array
	{
		$known = self::Known($scopes);

		return self::Known(array_merge($known, ...array_map(fn (string $scope) => self::INCLUDES[$scope] ?? [], $known)));
	}

	/**
	 * What a token may use under a ceiling, without the scopes that another one of them includes.
	 *
	 * @param string[] $scopes
	 * @param string[] $ceiling
	 * @return string[]
	 */
	public static function Within(array $scopes, array $ceiling): array
	{
		$allowed = array_intersect(self::Expand($scopes), self::Expand($ceiling));

		return self::Known(array_diff($allowed, ...array_values(array_map(fn (string $scope) => self::INCLUDES[$scope] ?? [], $allowed))));
	}

	/** Classify the route once for both the host policy and the database principal. */
	public static function PermissionProfile(string $pattern): string
	{
		return match (true)
		{
			$pattern === '/api/system/info' => 'system',
			preg_match(self::MEDICATION_ROUTES, $pattern) === 1 => 'medications',
			str_starts_with($pattern, '/api/files/') => 'files',
			str_starts_with($pattern, '/api/labels/') => 'labels',
			default => 'standard'
		};
	}

	/**
	 * @param string[] $scopes
	 * @return string[] Permission names, for User::LimitCredentialTo()
	 */
	public static function PermissionsOf(array $scopes, string $pattern = ''): array
	{
		$profile = self::PermissionProfile($pattern);
		// A household read covers the version and booking capability. The four
		// environment fields stay private even if a future bundle adds SYSTEM_INFO_READ.
		if ($profile === 'system')
		{
			return [];
		}

		if ($profile === 'medications')
		{
			return in_array(self::READ_MEDICATIONS, self::Expand($scopes), true) ? self::MEDICATION_READS : [];
		}

		$baseRead = in_array(self::READ_BASE, self::Expand($scopes), true);
		if ($profile === 'files')
		{
			return $baseRead ? [...self::RESOURCE_READS, ...self::FILE_READS] : [];
		}

		if ($profile === 'labels')
		{
			return $baseRead ? [
				User::PERMISSION_LOCATIONS_READ, User::PERMISSION_PRODUCTS_READ, User::PERMISSION_STOCK_ENTRIES_READ,
				User::PERMISSION_RECIPES_READ, User::PERMISSION_CHORES_READ, User::PERMISSION_BATTERIES_READ
			] : [];
		}

		return array_merge([], ...array_map(fn (string $scope) => self::PERMISSIONS[$scope], self::Known($scopes)));
	}

	/** For impact previews and grant explanations only. File reads apply on file routes, never as a general token ceiling. */
	public static function PermissionsAcrossRoutes(array $scopes): array
	{
		$permissions = self::PermissionsOf($scopes);
		return in_array(self::READ_BASE, self::Expand($scopes), true) ? [...$permissions, ...self::FILE_READS] : $permissions;
	}

	/** Whether the scopes allow no write, which makes the token read-only (ADR-0055 decision 5). */
	public static function AreReadOnly(array $scopes): bool
	{
		return array_diff(self::Known($scopes), [self::READ_BASE, self::READ_MEDICATIONS, self::READ_ALL]) === [];
	}

	/**
	 * What an operation needs from a token.
	 *
	 * @param string $pattern The route's pattern as routes.php declares it, with the group prefix
	 * @param string|null $entity The {entity} argument of the route, when it has one
	 * @return array{0: string[], 1: string[]}|null Scopes and permissions, or null when no token may use it
	 */
	public static function Requirements(string $method, string $pattern, ?string $entity): ?array
	{
		if ($entity !== null && in_array($entity, self::ENTITIES_REFUSED, true))
		{
			return null;
		}

		if ($entity !== null && str_starts_with($pattern, '/api/objects/') && isset(self::OBJECT_WRITES[$entity][$method]))
		{
			return [[self::OBJECT_WRITES[$entity][$method]], [EntityWritePolicy::PERMISSIONS[$entity][$method]]];
		}

		$method = $method === 'HEAD' ? 'GET' : $method;

		if (isset(self::OPERATIONS[$method . ' ' . $pattern]))
		{
			return self::OPERATIONS[$method . ' ' . $pattern];
		}

		if ($method !== 'GET' || in_array($pattern, self::READS_REFUSED, true))
		{
			return null;
		}

		if (in_array($pattern, self::READS_WITHOUT_SCOPE, true))
		{
			return [[], []];
		}

		if ($entity !== null && (str_starts_with($pattern, '/api/objects/') || str_starts_with($pattern, '/api/userfields/')))
		{
			// The user's own profile fields have a separate self exception in the controller.
			$read = str_starts_with($entity, 'userentity-') ? User::PERMISSION_USEROBJECTS_READ : (EntityReadPolicy::PERMISSIONS[$entity] ?? null);
			return [[self::READ_BASE], $read === null || $entity === 'users' ? [] : [$read]];
		}

		return [[preg_match(self::MEDICATION_ROUTES, $pattern) === 1 ? self::READ_MEDICATIONS : self::READ_BASE], self::HOUSEHOLD_READS[$pattern] ?? []];
	}
}
