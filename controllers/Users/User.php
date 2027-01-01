<?php

namespace Victual\Controllers\Users;

use Victual\Services\DatabaseService;
use LessQL\Result;

/**
 * Permission helper for the currently authenticated user (VICTUAL_USER_ID):
 * defines all known permission names as PERMISSION_* constants and offers
 * static checks against the resolved permissions in the database.
 */
class User
{
	const PERMISSION_ADMIN = 'ADMIN';
	const PERMISSION_STOCK_VIEW = 'STOCK_VIEW';
	const PERMISSION_SHOPPINGLIST_VIEW = 'SHOPPINGLIST_VIEW';
	const PERMISSION_CHORES_VIEW = 'CHORES_VIEW';
	const PERMISSION_TASKS_VIEW = 'TASKS_VIEW';
	const PERMISSION_RECIPES_VIEW = 'RECIPES_VIEW';
	const PERMISSION_MEALPLAN_VIEW = 'MEALPLAN_VIEW';
	const PERMISSION_STOCK_PRICES_VIEW = 'STOCK_PRICES_VIEW';
	const PERMISSION_BATTERIES_VIEW = 'BATTERIES_VIEW';
	const PERMISSION_CALENDAR_VIEW = 'CALENDAR_VIEW';
	const PERMISSION_EQUIPMENT_VIEW = 'EQUIPMENT_VIEW';

	const PERMISSION_BATTERIES = 'BATTERIES';
	const PERMISSION_BATTERIES_TRACK_CHARGE_CYCLE = 'BATTERIES_TRACK_CHARGE_CYCLE';
	const PERMISSION_BATTERIES_UNDO_CHARGE_CYCLE = 'BATTERIES_UNDO_CHARGE_CYCLE';
	const PERMISSION_CALENDAR = 'CALENDAR';
	const PERMISSION_CHORES = 'CHORES';
	const PERMISSION_CHORE_TRACK_EXECUTION = 'CHORE_TRACK_EXECUTION';
	const PERMISSION_CHORE_UNDO_EXECUTION = 'CHORE_UNDO_EXECUTION';
	const PERMISSION_EQUIPMENT = 'EQUIPMENT';
	const PERMISSION_MASTER_DATA_ADD = 'MASTER_DATA_ADD';
	const PERMISSION_MASTER_DATA_EDIT = 'MASTER_DATA_EDIT';
	const PERMISSION_RECIPES = 'RECIPES';
	const PERMISSION_RECIPES_MEALPLAN = 'RECIPES_MEALPLAN';
	const PERMISSION_SHOPPINGLIST = 'SHOPPINGLIST';
	const PERMISSION_SHOPPINGLIST_ITEMS_ADD = 'SHOPPINGLIST_ITEMS_ADD';
	const PERMISSION_SHOPPINGLIST_ITEMS_DELETE = 'SHOPPINGLIST_ITEMS_DELETE';
	const PERMISSION_STOCK = 'STOCK';
	const PERMISSION_STOCK_CONSUME = 'STOCK_CONSUME';
	const PERMISSION_STOCK_EDIT = 'STOCK_EDIT';
	const PERMISSION_STOCK_INVENTORY = 'STOCK_INVENTORY';
	const PERMISSION_STOCK_OPEN = 'STOCK_OPEN';
	const PERMISSION_STOCK_PURCHASE = 'STOCK_PURCHASE';
	const PERMISSION_STOCK_TRANSFER = 'STOCK_TRANSFER';
	const PERMISSION_TASKS = 'TASKS';
	const PERMISSION_TASKS_MARK_COMPLETED = 'TASKS_MARK_COMPLETED';
	const PERMISSION_TASKS_UNDO_EXECUTION = 'TASKS_UNDO_EXECUTION';
	const PERMISSION_USERS = 'USERS';
	const PERMISSION_USERS_CREATE = 'USERS_CREATE';
	const PERMISSION_USERS_EDIT = 'USERS_EDIT';
	const PERMISSION_USERS_EDIT_SELF = 'USERS_EDIT_SELF';
	const PERMISSION_USERS_READ = 'USERS_READ';

	// ADR-0057's catalog (plan 42, docs/plans/landed/42-permission-catalog.md), seeded by migration
	// 0320 under the parents migrations/0320.pgsql.sql's permission_catalog_leaves() lists, in
	// that function's order. One constant per leaf, named after it.
	// tests/Pgsql/PermissionConstantsTest.php holds this set equal to permission_hierarchy.
	//
	// A permission with children is a bundle (ADR-0057 decision 2): a check against one ignores
	// a leaf granted alone. tests/Pgsql/BundleCheckTest.php refuses a new one.
	// LABELS_ADMIN is listed first, as the catalog lists it.
	const PERMISSION_LABELS_ADMIN = 'LABELS_ADMIN';

	// Stock master data
	const PERMISSION_PRODUCTS_CREATE = 'PRODUCTS_CREATE';
	const PERMISSION_PRODUCTS_READ = 'PRODUCTS_READ';
	const PERMISSION_PRODUCTS_UPDATE = 'PRODUCTS_UPDATE';
	const PERMISSION_PRODUCTS_DELETE = 'PRODUCTS_DELETE';
	const PERMISSION_PRODUCT_BARCODES_CREATE = 'PRODUCT_BARCODES_CREATE';
	const PERMISSION_PRODUCT_BARCODES_READ = 'PRODUCT_BARCODES_READ';
	const PERMISSION_PRODUCT_BARCODES_UPDATE = 'PRODUCT_BARCODES_UPDATE';
	const PERMISSION_PRODUCT_BARCODES_DELETE = 'PRODUCT_BARCODES_DELETE';
	const PERMISSION_LOCATIONS_CREATE = 'LOCATIONS_CREATE';
	const PERMISSION_LOCATIONS_READ = 'LOCATIONS_READ';
	const PERMISSION_LOCATIONS_UPDATE = 'LOCATIONS_UPDATE';
	const PERMISSION_LOCATIONS_DELETE = 'LOCATIONS_DELETE';
	const PERMISSION_PRODUCT_GROUPS_CREATE = 'PRODUCT_GROUPS_CREATE';
	const PERMISSION_PRODUCT_GROUPS_READ = 'PRODUCT_GROUPS_READ';
	const PERMISSION_PRODUCT_GROUPS_UPDATE = 'PRODUCT_GROUPS_UPDATE';
	const PERMISSION_PRODUCT_GROUPS_DELETE = 'PRODUCT_GROUPS_DELETE';
	const PERMISSION_QUANTITY_UNITS_CREATE = 'QUANTITY_UNITS_CREATE';
	const PERMISSION_QUANTITY_UNITS_READ = 'QUANTITY_UNITS_READ';
	const PERMISSION_QUANTITY_UNITS_UPDATE = 'QUANTITY_UNITS_UPDATE';
	const PERMISSION_QUANTITY_UNITS_DELETE = 'QUANTITY_UNITS_DELETE';
	const PERMISSION_QUANTITY_UNIT_CONVERSIONS_CREATE = 'QUANTITY_UNIT_CONVERSIONS_CREATE';
	const PERMISSION_QUANTITY_UNIT_CONVERSIONS_READ = 'QUANTITY_UNIT_CONVERSIONS_READ';
	const PERMISSION_QUANTITY_UNIT_CONVERSIONS_UPDATE = 'QUANTITY_UNIT_CONVERSIONS_UPDATE';
	const PERMISSION_QUANTITY_UNIT_CONVERSIONS_DELETE = 'QUANTITY_UNIT_CONVERSIONS_DELETE';
	const PERMISSION_STORES_CREATE = 'STORES_CREATE';
	const PERMISSION_STORES_READ = 'STORES_READ';
	const PERMISSION_STORES_UPDATE = 'STORES_UPDATE';
	const PERMISSION_STORES_DELETE = 'STORES_DELETE';
	const PERMISSION_STORAGE_CLASSES_CREATE = 'STORAGE_CLASSES_CREATE';
	const PERMISSION_STORAGE_CLASSES_READ = 'STORAGE_CLASSES_READ';
	const PERMISSION_STORAGE_CLASSES_UPDATE = 'STORAGE_CLASSES_UPDATE';
	const PERMISSION_STORAGE_CLASSES_DELETE = 'STORAGE_CLASSES_DELETE';
	const PERMISSION_PRODUCT_SUBSTITUTIONS_CREATE = 'PRODUCT_SUBSTITUTIONS_CREATE';
	const PERMISSION_PRODUCT_SUBSTITUTIONS_READ = 'PRODUCT_SUBSTITUTIONS_READ';
	const PERMISSION_PRODUCT_SUBSTITUTIONS_UPDATE = 'PRODUCT_SUBSTITUTIONS_UPDATE';
	const PERMISSION_PRODUCT_SUBSTITUTIONS_DELETE = 'PRODUCT_SUBSTITUTIONS_DELETE';
	const PERMISSION_PRODUCT_MINIMUM_STOCK_CREATE = 'PRODUCT_MINIMUM_STOCK_CREATE';
	const PERMISSION_PRODUCT_MINIMUM_STOCK_READ = 'PRODUCT_MINIMUM_STOCK_READ';
	const PERMISSION_PRODUCT_MINIMUM_STOCK_UPDATE = 'PRODUCT_MINIMUM_STOCK_UPDATE';
	const PERMISSION_PRODUCT_MINIMUM_STOCK_DELETE = 'PRODUCT_MINIMUM_STOCK_DELETE';
	const PERMISSION_MQTT_PRODUCT_ENTITIES_CREATE = 'MQTT_PRODUCT_ENTITIES_CREATE';
	const PERMISSION_MQTT_PRODUCT_ENTITIES_READ = 'MQTT_PRODUCT_ENTITIES_READ';
	const PERMISSION_MQTT_PRODUCT_ENTITIES_UPDATE = 'MQTT_PRODUCT_ENTITIES_UPDATE';
	const PERMISSION_MQTT_PRODUCT_ENTITIES_DELETE = 'MQTT_PRODUCT_ENTITIES_DELETE';

	// Stock
	const PERMISSION_STOCK_ENTRIES_READ = 'STOCK_ENTRIES_READ';
	const PERMISSION_STOCK_ENTRIES_UPDATE = 'STOCK_ENTRIES_UPDATE';
	const PERMISSION_STOCK_JOURNAL_READ = 'STOCK_JOURNAL_READ';

	// Shopping
	const PERMISSION_SHOPPING_LISTS_CREATE = 'SHOPPING_LISTS_CREATE';
	const PERMISSION_SHOPPING_LISTS_READ = 'SHOPPING_LISTS_READ';
	const PERMISSION_SHOPPING_LISTS_UPDATE = 'SHOPPING_LISTS_UPDATE';
	const PERMISSION_SHOPPING_LISTS_DELETE = 'SHOPPING_LISTS_DELETE';
	const PERMISSION_SHOPPING_LIST_ITEMS_CREATE = 'SHOPPING_LIST_ITEMS_CREATE';
	const PERMISSION_SHOPPING_LIST_ITEMS_READ = 'SHOPPING_LIST_ITEMS_READ';
	const PERMISSION_SHOPPING_LIST_ITEMS_UPDATE = 'SHOPPING_LIST_ITEMS_UPDATE';
	const PERMISSION_SHOPPING_LIST_ITEMS_DELETE = 'SHOPPING_LIST_ITEMS_DELETE';

	// Recipes and meal plan
	const PERMISSION_RECIPES_CREATE = 'RECIPES_CREATE';
	const PERMISSION_RECIPES_READ = 'RECIPES_READ';
	const PERMISSION_RECIPES_UPDATE = 'RECIPES_UPDATE';
	const PERMISSION_RECIPES_DELETE = 'RECIPES_DELETE';
	const PERMISSION_RECIPE_INGREDIENTS_CREATE = 'RECIPE_INGREDIENTS_CREATE';
	const PERMISSION_RECIPE_INGREDIENTS_READ = 'RECIPE_INGREDIENTS_READ';
	const PERMISSION_RECIPE_INGREDIENTS_UPDATE = 'RECIPE_INGREDIENTS_UPDATE';
	const PERMISSION_RECIPE_INGREDIENTS_DELETE = 'RECIPE_INGREDIENTS_DELETE';
	const PERMISSION_RECIPE_NESTINGS_CREATE = 'RECIPE_NESTINGS_CREATE';
	const PERMISSION_RECIPE_NESTINGS_READ = 'RECIPE_NESTINGS_READ';
	const PERMISSION_RECIPE_NESTINGS_UPDATE = 'RECIPE_NESTINGS_UPDATE';
	const PERMISSION_RECIPE_NESTINGS_DELETE = 'RECIPE_NESTINGS_DELETE';
	const PERMISSION_MEAL_PLAN_ENTRIES_CREATE = 'MEAL_PLAN_ENTRIES_CREATE';
	const PERMISSION_MEAL_PLAN_ENTRIES_READ = 'MEAL_PLAN_ENTRIES_READ';
	const PERMISSION_MEAL_PLAN_ENTRIES_UPDATE = 'MEAL_PLAN_ENTRIES_UPDATE';
	const PERMISSION_MEAL_PLAN_ENTRIES_DELETE = 'MEAL_PLAN_ENTRIES_DELETE';
	const PERMISSION_MEAL_PLAN_SECTIONS_CREATE = 'MEAL_PLAN_SECTIONS_CREATE';
	const PERMISSION_MEAL_PLAN_SECTIONS_READ = 'MEAL_PLAN_SECTIONS_READ';
	const PERMISSION_MEAL_PLAN_SECTIONS_UPDATE = 'MEAL_PLAN_SECTIONS_UPDATE';
	const PERMISSION_MEAL_PLAN_SECTIONS_DELETE = 'MEAL_PLAN_SECTIONS_DELETE';

	// Chores, tasks, batteries and equipment
	const PERMISSION_CHORES_CREATE = 'CHORES_CREATE';
	const PERMISSION_CHORES_READ = 'CHORES_READ';
	const PERMISSION_CHORES_UPDATE = 'CHORES_UPDATE';
	const PERMISSION_CHORES_DELETE = 'CHORES_DELETE';
	const PERMISSION_CHORE_LOG_READ = 'CHORE_LOG_READ';
	const PERMISSION_TASKS_CREATE = 'TASKS_CREATE';
	const PERMISSION_TASKS_READ = 'TASKS_READ';
	const PERMISSION_TASKS_UPDATE = 'TASKS_UPDATE';
	const PERMISSION_TASKS_DELETE = 'TASKS_DELETE';
	const PERMISSION_TASK_CATEGORIES_CREATE = 'TASK_CATEGORIES_CREATE';
	const PERMISSION_TASK_CATEGORIES_READ = 'TASK_CATEGORIES_READ';
	const PERMISSION_TASK_CATEGORIES_UPDATE = 'TASK_CATEGORIES_UPDATE';
	const PERMISSION_TASK_CATEGORIES_DELETE = 'TASK_CATEGORIES_DELETE';
	const PERMISSION_BATTERIES_CREATE = 'BATTERIES_CREATE';
	const PERMISSION_BATTERIES_READ = 'BATTERIES_READ';
	const PERMISSION_BATTERIES_UPDATE = 'BATTERIES_UPDATE';
	const PERMISSION_BATTERIES_DELETE = 'BATTERIES_DELETE';
	const PERMISSION_BATTERY_CHARGE_CYCLES_READ = 'BATTERY_CHARGE_CYCLES_READ';
	const PERMISSION_EQUIPMENT_CREATE = 'EQUIPMENT_CREATE';
	const PERMISSION_EQUIPMENT_READ = 'EQUIPMENT_READ';
	const PERMISSION_EQUIPMENT_UPDATE = 'EQUIPMENT_UPDATE';
	const PERMISSION_EQUIPMENT_DELETE = 'EQUIPMENT_DELETE';

	// User fields, custom entities and files
	const PERMISSION_USERFIELDS_CREATE = 'USERFIELDS_CREATE';
	const PERMISSION_USERFIELDS_READ = 'USERFIELDS_READ';
	const PERMISSION_USERFIELDS_UPDATE = 'USERFIELDS_UPDATE';
	const PERMISSION_USERFIELDS_DELETE = 'USERFIELDS_DELETE';
	const PERMISSION_USERENTITIES_CREATE = 'USERENTITIES_CREATE';
	const PERMISSION_USERENTITIES_READ = 'USERENTITIES_READ';
	const PERMISSION_USERENTITIES_UPDATE = 'USERENTITIES_UPDATE';
	const PERMISSION_USERENTITIES_DELETE = 'USERENTITIES_DELETE';
	const PERMISSION_USEROBJECTS_CREATE = 'USEROBJECTS_CREATE';
	const PERMISSION_USEROBJECTS_READ = 'USEROBJECTS_READ';
	const PERMISSION_USEROBJECTS_UPDATE = 'USEROBJECTS_UPDATE';
	const PERMISSION_USEROBJECTS_DELETE = 'USEROBJECTS_DELETE';
	const PERMISSION_USERFIELD_VALUES_UPDATE = 'USERFIELD_VALUES_UPDATE';
	const PERMISSION_PRODUCT_PICTURES_CREATE = 'PRODUCT_PICTURES_CREATE';
	const PERMISSION_PRODUCT_PICTURES_READ = 'PRODUCT_PICTURES_READ';
	const PERMISSION_PRODUCT_PICTURES_DELETE = 'PRODUCT_PICTURES_DELETE';
	const PERMISSION_RECIPE_PICTURES_CREATE = 'RECIPE_PICTURES_CREATE';
	const PERMISSION_RECIPE_PICTURES_READ = 'RECIPE_PICTURES_READ';
	const PERMISSION_RECIPE_PICTURES_DELETE = 'RECIPE_PICTURES_DELETE';
	const PERMISSION_EQUIPMENT_MANUALS_CREATE = 'EQUIPMENT_MANUALS_CREATE';
	const PERMISSION_EQUIPMENT_MANUALS_READ = 'EQUIPMENT_MANUALS_READ';
	const PERMISSION_EQUIPMENT_MANUALS_DELETE = 'EQUIPMENT_MANUALS_DELETE';
	const PERMISSION_USERFILES_CREATE = 'USERFILES_CREATE';
	const PERMISSION_USERFILES_DELETE = 'USERFILES_DELETE';
	const PERMISSION_USER_PICTURES_CREATE = 'USER_PICTURES_CREATE';
	const PERMISSION_USER_PICTURES_READ = 'USER_PICTURES_READ';
	const PERMISSION_USER_PICTURES_DELETE = 'USER_PICTURES_DELETE';

	// Label subsystem
	const PERMISSION_LABEL_PRINTERS_CREATE = 'LABEL_PRINTERS_CREATE';
	const PERMISSION_LABEL_PRINTERS_READ = 'LABEL_PRINTERS_READ';
	const PERMISSION_LABEL_PRINTERS_UPDATE = 'LABEL_PRINTERS_UPDATE';
	const PERMISSION_LABEL_PRINTERS_DELETE = 'LABEL_PRINTERS_DELETE';
	const PERMISSION_LABEL_WORKERS_CREATE = 'LABEL_WORKERS_CREATE';
	const PERMISSION_LABEL_WORKERS_READ = 'LABEL_WORKERS_READ';
	const PERMISSION_LABEL_WORKERS_UPDATE = 'LABEL_WORKERS_UPDATE';
	const PERMISSION_LABEL_DRIVERS_READ = 'LABEL_DRIVERS_READ';
	const PERMISSION_LABEL_WORKER_CAPABILITIES_READ = 'LABEL_WORKER_CAPABILITIES_READ';
	const PERMISSION_LABEL_PRINTER_STATUS_READ = 'LABEL_PRINTER_STATUS_READ';
	const PERMISSION_LABEL_TEMPLATES_CREATE = 'LABEL_TEMPLATES_CREATE';
	const PERMISSION_LABEL_TEMPLATES_READ = 'LABEL_TEMPLATES_READ';
	const PERMISSION_LABEL_TEMPLATES_UPDATE = 'LABEL_TEMPLATES_UPDATE';
	const PERMISSION_LABEL_TEMPLATE_VERSIONS_READ = 'LABEL_TEMPLATE_VERSIONS_READ';
	const PERMISSION_LABEL_ASSETS_CREATE = 'LABEL_ASSETS_CREATE';
	const PERMISSION_LABEL_ASSETS_READ = 'LABEL_ASSETS_READ';
	const PERMISSION_LABEL_MEDIA_PROFILES_READ = 'LABEL_MEDIA_PROFILES_READ';
	const PERMISSION_LABEL_RENDER_REQUESTS_READ = 'LABEL_RENDER_REQUESTS_READ';
	const PERMISSION_PRINT_JOBS_READ = 'PRINT_JOBS_READ';
	const PERMISSION_PRINT_ATTEMPTS_READ = 'PRINT_ATTEMPTS_READ';
	const PERMISSION_PRINT_EVIDENCE_READ = 'PRINT_EVIDENCE_READ';

	// Users, roles, keys and settings
	const PERMISSION_USER_ACCOUNTS_CREATE = 'USER_ACCOUNTS_CREATE';
	const PERMISSION_USER_ACCOUNTS_READ = 'USER_ACCOUNTS_READ';
	const PERMISSION_USER_ACCOUNTS_UPDATE = 'USER_ACCOUNTS_UPDATE';
	const PERMISSION_USER_ACCOUNTS_DELETE = 'USER_ACCOUNTS_DELETE';
	const PERMISSION_USER_PERMISSIONS_READ = 'USER_PERMISSIONS_READ';
	const PERMISSION_USER_PERMISSIONS_UPDATE = 'USER_PERMISSIONS_UPDATE';
	const PERMISSION_PERMISSIONS_READ = 'PERMISSIONS_READ';
	const PERMISSION_SERVICE_ACCOUNTS_MANAGE = 'SERVICE_ACCOUNTS_MANAGE';
	const PERMISSION_GROUPS_CREATE = 'GROUPS_CREATE';
	const PERMISSION_GROUPS_READ = 'GROUPS_READ';
	const PERMISSION_GROUPS_UPDATE = 'GROUPS_UPDATE';
	const PERMISSION_GROUPS_DELETE = 'GROUPS_DELETE';
	const PERMISSION_GROUP_MEMBERS_UPDATE = 'GROUP_MEMBERS_UPDATE';
	const PERMISSION_ROLES_CREATE = 'ROLES_CREATE';
	const PERMISSION_ROLES_READ = 'ROLES_READ';
	const PERMISSION_ROLES_UPDATE = 'ROLES_UPDATE';
	const PERMISSION_ROLES_DELETE = 'ROLES_DELETE';
	const PERMISSION_ROLE_PERMISSIONS_READ = 'ROLE_PERMISSIONS_READ';
	const PERMISSION_ROLE_PERMISSIONS_UPDATE = 'ROLE_PERMISSIONS_UPDATE';
	const PERMISSION_USER_ROLES_READ = 'USER_ROLES_READ';
	const PERMISSION_USER_ROLES_UPDATE = 'USER_ROLES_UPDATE';
	const PERMISSION_AUTH_AUDIT_VIEW = 'AUTH_AUDIT_VIEW';
	const PERMISSION_API_KEYS_READ = 'API_KEYS_READ';
	const PERMISSION_API_KEYS_DELETE = 'API_KEYS_DELETE';

	// Medication consumption
	const PERMISSION_CONSUMPTION_PRESETS_CREATE = 'CONSUMPTION_PRESETS_CREATE';
	const PERMISSION_CONSUMPTION_PRESETS_READ = 'CONSUMPTION_PRESETS_READ';
	const PERMISSION_CONSUMPTION_PRESETS_UPDATE = 'CONSUMPTION_PRESETS_UPDATE';
	const PERMISSION_CONSUMPTION_PRESETS_DELETE = 'CONSUMPTION_PRESETS_DELETE';
	const PERMISSION_CONSUMPTION_SHARES_CREATE = 'CONSUMPTION_SHARES_CREATE';
	const PERMISSION_CONSUMPTION_SHARES_READ = 'CONSUMPTION_SHARES_READ';
	const PERMISSION_CONSUMPTION_SHARES_UPDATE = 'CONSUMPTION_SHARES_UPDATE';
	const PERMISSION_CONSUMPTION_SHARES_DELETE = 'CONSUMPTION_SHARES_DELETE';
	const PERMISSION_CONSUMPTION_REFILLS_CREATE = 'CONSUMPTION_REFILLS_CREATE';
	const PERMISSION_CONSUMPTION_REFILLS_READ = 'CONSUMPTION_REFILLS_READ';
	const PERMISSION_CONSUMPTION_REFILLS_UPDATE = 'CONSUMPTION_REFILLS_UPDATE';
	const PERMISSION_CONSUMPTION_EVENTS_READ = 'CONSUMPTION_EVENTS_READ';
	const PERMISSION_CONSUMPTION_EVENTS_UPDATE = 'CONSUMPTION_EVENTS_UPDATE';
	const PERMISSION_CONSUMPTION_EVENTS_DELETE = 'CONSUMPTION_EVENTS_DELETE';
	const PERMISSION_CONSUMPTION_MAPPINGS_READ = 'CONSUMPTION_MAPPINGS_READ';
	const PERMISSION_CONSUMPTION_MAPPINGS_UPDATE = 'CONSUMPTION_MAPPINGS_UPDATE';
	const PERMISSION_CONSUMPTION_MAPPINGS_DELETE = 'CONSUMPTION_MAPPINGS_DELETE';

	// Calendar and system routes
	const PERMISSION_SYSTEM_INFO_READ = 'SYSTEM_INFO_READ';

	// Domain actions
	const PERMISSION_STOCK_BOOKINGS_UNDO = 'STOCK_BOOKINGS_UNDO';
	const PERMISSION_PRODUCTS_MERGE = 'PRODUCTS_MERGE';
	const PERMISSION_SHOPPING_LISTS_PRINT = 'SHOPPING_LISTS_PRINT';
	const PERMISSION_CHORES_ASSIGN = 'CHORES_ASSIGN';
	const PERMISSION_CHORES_MERGE = 'CHORES_MERGE';
	const PERMISSION_LABELS_PRINT = 'LABELS_PRINT';
	const PERMISSION_LABEL_JOBS_REPRINT = 'LABEL_JOBS_REPRINT';
	const PERMISSION_LABEL_JOBS_CANCEL = 'LABEL_JOBS_CANCEL';
	const PERMISSION_LABEL_ARTIFACTS_PROMOTE = 'LABEL_ARTIFACTS_PROMOTE';

	// The permission that gated each new leaf's operation before the leaf existed, where it is not

	// the leaf's nearest pre-existing ancestor. JSON null means no permission: every

	// authenticated caller could perform the operation.

	/**
	 * Grabs the shared database connection.
	 */
	public function __construct()
	{
		$this->DB = DatabaseService::GetInstance()->GetDbConnection();
	}

	/** @var \LessQL\Database Fluent database connection */
	protected $DB;

	/**
	 * What the credential of this request may use at most, as [permission name => true], or
	 * null when the credential carries every right of its user (a session, an unscoped key).
	 *
	 * Request state, set while the request is authenticated and never cached between requests
	 * (ADR-0007): PHP discards a static when the request ends.
	 *
	 * @var array<string, true>|null
	 */
	private static ?array $CredentialCeiling = null;

	/**
	 * Limits the acting credential to the given permissions. By default this includes their grants
	 * through the hierarchy, for the rest of the request (ADR-0044 decisions 2 and 3,
	 * ADR-0055 decision 5). OAuth lists exact permissions because booking actions also have
	 * unrelated descendants, including medication writes.
	 *
	 * The one path for every credential that carries less than its user: a scoped API key
	 * (plan 37), and a token's scopes and its grant's ceiling (plan 47). It can only narrow. A
	 * second call intersects with the first, so the order does not matter and no caller can
	 * widen what another set. A name permission_hierarchy does not hold confers nothing, and
	 * an empty list leaves the credential with no permission.
	 *
	 * The user's own permissions still apply: a listed permission the user lacks is not
	 * granted.
	 *
	 * @param string[] $permissionNames
	 */
	public static function LimitCredentialTo(array $permissionNames, bool $includeChildren = true): void
	{
		$ids = [];

		if (!empty($permissionNames))
		{
			foreach ((new self())->DB->permission_hierarchy()->where('name', array_values($permissionNames)) as $row)
			{
				$ids[] = (int)$row->id;
			}
		}

		$allowed = array_fill_keys(self::PermissionNamesGrantedBy($ids), true);
		if (!$includeChildren)
		{
			$allowed = array_intersect_key($allowed, array_flip($permissionNames));
		}

		self::$CredentialCeiling = self::$CredentialCeiling === null
			? $allowed
			: array_intersect_key(self::$CredentialCeiling, $allowed);
	}

	/**
	 * Test-only: removes the ceiling, which nothing in a request may do.
	 *
	 * @internal Test support only
	 */
	public static function ResetCredentialCeilingForTest(): void
	{
		self::$CredentialCeiling = null;
	}

	/**
	 * Whether the acting credential's ceiling, when it has one, includes the permission.
	 */
	private static function CeilingAllows(string $permission): bool
	{
		return self::$CredentialCeiling === null || isset(self::$CredentialCeiling[$permission]);
	}

	/**
	 * Whether $userId is the user this request acts as. False where nobody is authenticated,
	 * such as a command line tool.
	 */
	private static function IsActingUser(int $userId): bool
	{
		return defined('VICTUAL_USER_ID') && $userId === (int)VICTUAL_USER_ID;
	}

	/**
	 * Whether the given user has the permission (resolved), for a service that is passed the
	 * user it works for. For the acting user the answer is what the credential may use, as
	 * HasPermission() gives it; for anyone else it is what that user holds.
	 *
	 * A service asks this rather than reading user_permissions_resolved, which knows nothing
	 * of the credential. tests/Pgsql/CredentialCeilingTest.php refuses a new direct reader.
	 *
	 * @param string $permission One of the PERMISSION_* constants
	 */
	public static function UserHasPermission(int $userId, string $permission): bool
	{
		if (self::IsActingUser($userId) && !self::CeilingAllows($permission))
		{
			return false;
		}

		return (new self())->DB->user_permissions_resolved()
			->where('user_id', $userId)->where('permission_name', $permission)->fetch() !== null;
	}

	/**
	 * The ids of every user who holds the permission (resolved). What the users hold and not
	 * what a credential may use, so the acting user is not limited by the ceiling here: this
	 * answers questions about the installation, such as who its administrators are.
	 *
	 * @param string $permission One of the PERMISSION_* constants
	 * @return int[]
	 */
	public static function IdsOfUsersHolding(string $permission): array
	{
		$ids = [];

		foreach ((new self())->DB->user_permissions_resolved()->where('permission_name', $permission) as $row)
		{
			$ids[] = (int)$row->user_id;
		}

		return array_values(array_unique($ids));
	}

	/**
	 * Static convenience wrapper around GetPermissionList().
	 *
	 * @return Result|array[] The current user's rows from the uihelper_user_permissions view
	 */
	public static function PermissionList()
	{
		$user = new self();
		return $user->GetPermissionList();
	}

	/**
	 * Asserts that the current user has the given permission.
	 *
	 * @param \Psr\Http\Message\ServerRequestInterface $request The current request (needed to construct the exception)
	 * @param string $permission One of the PERMISSION_* constants
	 * @throws PermissionMissingException When the permission is not granted
	 */
	public static function CheckPermission($request, string $permission): void
	{
		$user = new self();
		if (!$user->HasPermission($permission))
		{
			throw new PermissionMissingException($request, $permission);
		}
	}

	/** uihelper_user_permissions includes the hierarchy and the roles behind inherited grants. */
	public const GRANT_READS = [
		self::PERMISSION_USER_PERMISSIONS_READ, self::PERMISSION_PERMISSIONS_READ, self::PERMISSION_USER_ROLES_READ,
		self::PERMISSION_ROLES_READ, self::PERMISSION_ROLE_PERMISSIONS_READ
	];

	public static function CheckGrantReads($request): void
	{
		foreach (self::GRANT_READS as $permission)
		{
			self::CheckPermission($request, $permission);
		}
	}

	/**
	 * Returns the current user's permission rows from the uihelper_user_permissions
	 * view (used e.g. to expose permissions to the templates). Under a ceiling every row is
	 * still there, and one the credential may not use has has_permission 0.
	 *
	 * @return Result|array[]
	 */
	public function GetPermissionList()
	{
		$permissions = $this->DB->uihelper_user_permissions()->where('user_id', VICTUAL_USER_ID);

		if (self::$CredentialCeiling === null)
		{
			return $permissions;
		}

		$rows = [];

		foreach ($permissions as $row)
		{
			$data = $row->getData();
			$data['has_permission'] = self::CeilingAllows($data['permission_name']) ? $data['has_permission'] : 0;
			$rows[] = $data;
		}

		return $rows;
	}

	/**
	 * Whether the current user has the given permission (resolved, i.e. including
	 * permissions inherited via ADMIN/parent permissions) and the credential may use it.
	 *
	 * @param string $permission One of the PERMISSION_* constants
	 */
	public function HasPermission(string $permission): bool
	{
		if (!defined('VICTUAL_USER_ID'))
		{
			$principal = DatabaseService::GetInstance()->GetPrincipal();
			return $principal !== null && !$principal->ActsForAUser() && isset(self::$CredentialCeiling[$permission]);
		}
		return self::UserHasPermission((int)VICTUAL_USER_ID, $permission);
	}

	/**
	 * Whether the current user has ALL of the given permissions.
	 *
	 * @param string ...$permissions PERMISSION_* constants
	 * @return bool
	 */
	public static function HasPermissions(string ...$permissions)
	{
		$user = new self();

		foreach ($permissions as $permission)
		{
			if (!$user->HasPermission($permission))
			{
				return false;
			}
		}

		return true;
	}

	/**
	 * The resolved permission names held by the given user.
	 *
	 * Resolved, so a parent permission is counted along with everything it implies -
	 * USERS_CREATE resolves to USERS_EDIT and USERS_READ, and ADMIN to every permission in permission_hierarchy. That
	 * is what makes a set comparison over these the right question to ask about who may
	 * administer whom.
	 *
	 * For the acting user this is what the credential may use, so a narrow credential can
	 * neither administer nor grant beyond its ceiling. For any other user it is everything
	 * they hold: the ceiling belongs to the credential, not to the target of the question
	 * (ADR-0044 decision 3).
	 *
	 * @return string[]
	 */
	public static function ResolvedPermissionNames(int $userId): array
	{
		$names = self::HeldPermissionNames($userId);

		return self::IsActingUser($userId) ? array_values(array_filter($names, self::CeilingAllows(...))) : $names;
	}

	/**
	 * The resolved permission names the given user holds, whatever the acting credential may use
	 * of them. This is for telling a caller what more scope could reach, and never for deciding
	 * whether a request may proceed.
	 *
	 * @return string[]
	 */
	public static function HeldPermissionNames(int $userId): array
	{
		$names = [];

		foreach ((new self())->DB->user_permissions_resolved()->where('user_id', $userId) as $row)
		{
			$names[] = $row->permission_name;
		}

		return array_values(array_unique($names));
	}

	/**
	 * Whether the current user may administer the given one: edit them, delete them,
	 * change what they hold.
	 *
	 * The rule is that the target's resolved permissions are a subset of the caller's.
	 * Without it, USERS_EDIT let anybody who had it rewrite any administrator's password
	 * and log in as them - and it did not even need USERS_EDIT, because USERS_CREATE
	 * resolves to it (sweep finding S6). "May A administer B" has an answer today, from
	 * two views that already exist, and it is this one; it does not wait on the role model
	 * plan 19 designs, which widens those views without changing what a comparison over
	 * them means.
	 *
	 * A user holding nothing is administrable by anyone with the permission to act, since
	 * the empty set is a subset of everything. That is the intended reading.
	 */
	public static function MayAdminister(int $targetUserId): bool
	{
		if ($targetUserId === (int)VICTUAL_USER_ID)
		{
			return true;
		}

		$targetPermissions = self::ResolvedPermissionNames($targetUserId);
		$callerPermissions = self::ResolvedPermissionNames((int)VICTUAL_USER_ID);

		return empty(array_diff($targetPermissions, $callerPermissions));
	}

	/**
	 * Asserts that the current user may administer the given one.
	 *
	 * @throws PermissionMissingException When they may not
	 */
	public static function CheckMayAdminister($request, int $targetUserId): void
	{
		if (!self::MayAdminister($targetUserId))
		{
			throw new PermissionMissingException($request, 'a permission the target user holds');
		}
	}

	/**
	 * The permission names that granting the given permission ids would actually confer,
	 * following the hierarchy - so granting USERS_CREATE confers USERS_EDIT and
	 * USERS_READ too.
	 *
	 * @param int[] $permissionIds
	 * @return string[]
	 */
	public static function PermissionNamesGrantedBy(array $permissionIds): array
	{
		if (empty($permissionIds))
		{
			return [];
		}

		$user = new self();
		$names = [];

		foreach ($user->DB->permission_tree()->where('id', $permissionIds) as $row)
		{
			$names[] = $row->name;
		}

		return array_values(array_unique($names));
	}

	/**
	 * Asserts that every given id is a real permission, and that the current user holds
	 * everything granting them would confer.
	 *
	 * The existence half is sweep finding S27: the permissions endpoints took an id
	 * straight from the request body into an insert, so an id naming no permission was
	 * stored and silently granted nothing - a grant that looks like it worked and did not.
	 * The subset half is S5's second sentence, "never grant a permission the creating user
	 * lacks", and it is computed over the closure rather than over the ids so that granting
	 * a parent cannot smuggle in a child the caller does not hold.
	 *
	 * @param int[] $permissionIds
	 * @throws \Victual\Controllers\Api\EInvalidApiQuery When an id names no permission
	 * @throws PermissionMissingException When the caller does not hold what it would confer
	 */
	public static function CheckMayGrant($request, array $permissionIds): void
	{
		$user = new self();
		$known = [];

		foreach ($user->DB->permission_hierarchy() as $row)
		{
			$known[(string)$row->id] = true;
		}

		foreach ($permissionIds as $permissionId)
		{
			if (!array_key_exists((string)$permissionId, $known))
			{
				throw new \Victual\Controllers\Api\EInvalidApiQuery('No permission with id "' . $permissionId . '" exists');
			}
		}

		$wouldConfer = self::PermissionNamesGrantedBy($permissionIds);
		$callerHolds = self::ResolvedPermissionNames((int)VICTUAL_USER_ID);
		$missing = array_diff($wouldConfer, $callerHolds);

		if (!empty($missing))
		{
			throw new PermissionMissingException($request, implode(', ', $missing));
		}
	}

	/**
	 * Whether prices should be shown to the current user at all: the instance-wide feature
	 * flag is on AND the current user holds STOCK_PRICES_VIEW.
	 *
	 * Collapses two independent knobs (docs/plans/19-rbac.md, piece 2 "UI"): the flag says
	 * "this household does not track prices", the permission says "this person may not see
	 * them". Either being false hides prices; both being true is what shows them. Blade
	 * views that used to gate a price cell on VICTUAL_FEATURE_FLAG_STOCK_PRICE_TRACKING
	 * alone call this instead, and BaseController::Render() exposes it to every view as
	 * $pricesVisible so a template does not have to call it itself.
	 */
	public static function PricesVisible(): bool
	{
		if (!VICTUAL_FEATURE_FLAG_STOCK_PRICE_TRACKING)
		{
			return false;
		}

		$user = new self();
		return $user->HasPermission(self::PERMISSION_STOCK_PRICES_VIEW);
	}
}
