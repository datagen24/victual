<?php

namespace Victual\Services\OAuth;

use Victual\Controllers\Users\EntityReadPolicy;
use Victual\Controllers\Users\EntityWritePolicy;
use Victual\Controllers\Users\User;

/**
 * What the bundle scopes allow (ADR-0055 decision 5, ADR-0057 decision 9, ADR-0070).
 *
 * Two tables, because permissions alone do not contain a token. PERMISSIONS is the ceiling a
 * token's scopes put on its user's permissions. Several operations that change something check
 * only a view permission or none at all: sharing a consumption recipe checks STOCK_VIEW, and
 * saving a user setting or deleting one's own API key checks nothing. So OPERATIONS lists every
 * operation a token may use to change something, and any other is refused. An operation added
 * later is closed to tokens until it is listed.
 *
 * Most code still checks the older parent permissions, so a bundle names the permission that is
 * checked today, and its children come with it. Plan 42 pieces 3 to 9 update both tables as they
 * move the checks.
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
	 * The routes that serve medication records (ADR-0070 decision 2). They still check
	 * STOCK_VIEW until plan 42 piece 8, so keep the path check independent of the ceiling.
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

	// Labels and other unmigrated reads still need the parent until pieces 7 and 8.
	private const READS = [User::PERMISSION_STOCK_VIEW, ...self::RESOURCE_READS];

	/** Scope => the permissions it confers, before permission_hierarchy adds their children. */
	public const PERMISSIONS = [
		self::READ_BASE => self::READS,
		self::READ_MEDICATIONS => [User::PERMISSION_STOCK_VIEW],
		self::READ_ALL => self::READS,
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

	/** Reads a token may make whatever its scopes are: they tell the caller about itself. */
	public const READS_WITHOUT_SCOPE = ['/api/user', '/api/user/capabilities'];

	/**
	 * Reads no token may make: the calendar link returns a key that outlives the token, the
	 * thermal print drives a printer, and API keys, account links, connected
	 * apps, the sign-in requirement and the authentication audit are not a token's business (ADR-0055 decision 5, ADR-0067 decision 8).
	 */
	public const READS_REFUSED = ['/api/calendar/ical/sharing-link', '/api/print/shoppinglist/thermal', '/api/auth-audit', '/api/users/{userId}/identities', '/api/user/connected-apps', '/api/oauth/login-requirement'];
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

	/**
	 * @param string[] $scopes
	 * @return string[] Permission names, for User::LimitCredentialTo()
	 */
	public static function PermissionsOf(array $scopes, string $pattern = ''): array
	{
		// STOCK_VIEW also grants stock entry reads. A medication scope must never
		// supply those to a catalog write that can trigger automatic shopping updates.
		if (preg_match(self::MEDICATION_ROUTES, $pattern) !== 1)
		{
			$scopes = array_diff($scopes, [self::READ_MEDICATIONS]);
		}

		$baseRead = in_array(self::READ_BASE, self::Expand($scopes), true);
		if (str_starts_with($pattern, '/api/files/'))
		{
			return $baseRead ? [...self::RESOURCE_READS, ...self::FILE_READS] : [];
		}

		if (str_starts_with($pattern, '/api/labels/'))
		{
			return $baseRead ? [
				User::PERMISSION_LOCATIONS_READ, User::PERMISSION_PRODUCTS_READ, User::PERMISSION_STOCK_ENTRIES_READ,
				User::PERMISSION_RECIPES_READ, User::PERMISSION_CHORES_READ, User::PERMISSION_BATTERIES_READ
			] : [];
		}

		return array_merge([], ...array_map(fn (string $scope) => self::PERMISSIONS[$scope], self::Known($scopes)));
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

		if (str_starts_with($pattern, '/api/objects/') && isset(self::OBJECT_WRITES[$entity][$method]))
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

		return [[preg_match(self::MEDICATION_ROUTES, $pattern) === 1 ? self::READ_MEDICATIONS : self::READ_BASE], []];
	}
}
