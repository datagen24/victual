<?php

namespace Victual\Services;

use Victual\Controllers\GenericEntityController;
use Victual\Controllers\RecipesController;
use Victual\Controllers\StockController;
use Victual\Controllers\Users\LabelPermissions;
use Victual\Controllers\Users\User;

/**
 * Presentation data for the permission editors (plan 42, piece 13). Authorization
 * still uses the database tree. Grouping by resource does not imply inheritance.
 */
final class PermissionCatalog
{
	// Key presets copy grants into the editor. These are not authorization checks.
	private const PERMISSION_KEY_PRESETS = [
		'shopping' => [
			...StockController::SHOPPING_LIST_READS,
			'SHOPPING_LIST_ITEMS_CREATE', 'SHOPPING_LIST_ITEMS_UPDATE', 'SHOPPING_LIST_ITEMS_DELETE',
		],
		'consume' => ['STOCK_CONSUME', ...StockController::BOOKING_READS],
	];

	private const PERMISSION_GROUPS = [
		'Administration' => [
			'All features' => ['ADMIN'],
			'System information' => ['SYSTEM_INFO_READ'],
			'Authentication audit' => ['AUTH_AUDIT_VIEW'],
			'Service accounts' => ['SERVICE_ACCOUNTS_MANAGE'],
			'API keys' => ['API_KEYS_READ', 'API_KEYS_DELETE'],
		],
		'Users and access' => [
			'User management' => ['USERS', 'USERS_CREATE', 'USERS_EDIT', 'USERS_READ', 'USERS_EDIT_SELF'],
			'User accounts' => [
				'USER_ACCOUNTS_READ', 'USER_ACCOUNTS_CREATE', 'USER_ACCOUNTS_UPDATE',
				'USER_ACCOUNTS_DELETE',
			],
			'User pictures' => ['USER_PICTURES_READ', 'USER_PICTURES_CREATE', 'USER_PICTURES_DELETE'],
			'Direct permissions' => ['USER_PERMISSIONS_READ', 'USER_PERMISSIONS_UPDATE'],
			'Permission catalog' => ['PERMISSIONS_READ'],
			'Roles' => ['ROLES_READ', 'ROLES_CREATE', 'ROLES_UPDATE', 'ROLES_DELETE'],
			'Role permissions' => ['ROLE_PERMISSIONS_READ', 'ROLE_PERMISSIONS_UPDATE'],
			'Role assignments' => ['USER_ROLES_READ', 'USER_ROLES_UPDATE'],
			'Groups' => ['GROUPS_READ', 'GROUPS_CREATE', 'GROUPS_UPDATE', 'GROUPS_DELETE'],
			'Group members' => ['GROUP_MEMBERS_UPDATE'],
		],
		'Master data' => [
			'Master data permissions' => ['MASTER_DATA_ADD', 'MASTER_DATA_EDIT'],
			'Products' => ['PRODUCTS_READ', 'PRODUCTS_CREATE', 'PRODUCTS_UPDATE', 'PRODUCTS_DELETE', 'PRODUCTS_MERGE'],
			'Product pictures' => ['PRODUCT_PICTURES_READ', 'PRODUCT_PICTURES_CREATE', 'PRODUCT_PICTURES_DELETE'],
			'Product barcodes' => [
				'PRODUCT_BARCODES_READ', 'PRODUCT_BARCODES_CREATE', 'PRODUCT_BARCODES_UPDATE',
				'PRODUCT_BARCODES_DELETE',
			],
			'Product groups' => [
				'PRODUCT_GROUPS_READ', 'PRODUCT_GROUPS_CREATE', 'PRODUCT_GROUPS_UPDATE',
				'PRODUCT_GROUPS_DELETE',
			],
			'Locations' => ['LOCATIONS_READ', 'LOCATIONS_CREATE', 'LOCATIONS_UPDATE', 'LOCATIONS_DELETE'],
			'Quantity units' => [
				'QUANTITY_UNITS_READ', 'QUANTITY_UNITS_CREATE', 'QUANTITY_UNITS_UPDATE',
				'QUANTITY_UNITS_DELETE',
			],
			'Unit conversions' => [
				'QUANTITY_UNIT_CONVERSIONS_READ', 'QUANTITY_UNIT_CONVERSIONS_CREATE', 'QUANTITY_UNIT_CONVERSIONS_UPDATE',
				'QUANTITY_UNIT_CONVERSIONS_DELETE',
			],
			'Stores' => ['STORES_READ', 'STORES_CREATE', 'STORES_UPDATE', 'STORES_DELETE'],
			'Storage classes' => [
				'STORAGE_CLASSES_READ', 'STORAGE_CLASSES_CREATE', 'STORAGE_CLASSES_UPDATE',
				'STORAGE_CLASSES_DELETE',
			],
			'Product substitutions' => [
				'PRODUCT_SUBSTITUTIONS_READ', 'PRODUCT_SUBSTITUTIONS_CREATE', 'PRODUCT_SUBSTITUTIONS_UPDATE',
				'PRODUCT_SUBSTITUTIONS_DELETE',
			],
			'Minimum stock by location' => [
				'PRODUCT_MINIMUM_STOCK_READ', 'PRODUCT_MINIMUM_STOCK_CREATE', 'PRODUCT_MINIMUM_STOCK_UPDATE',
				'PRODUCT_MINIMUM_STOCK_DELETE',
			],
			'MQTT product entities' => [
				'MQTT_PRODUCT_ENTITIES_READ', 'MQTT_PRODUCT_ENTITIES_CREATE', 'MQTT_PRODUCT_ENTITIES_UPDATE',
				'MQTT_PRODUCT_ENTITIES_DELETE',
			],
		],
		'Stock' => [
			'Stock permissions' => ['STOCK', 'STOCK_VIEW', 'STOCK_EDIT'],
			'Bookings' => [
				'STOCK_PURCHASE', 'STOCK_CONSUME', 'STOCK_OPEN',
				'STOCK_TRANSFER', 'STOCK_INVENTORY', 'STOCK_BOOKINGS_UNDO',
			],
			'Prices' => ['STOCK_PRICES_VIEW'],
			'Stock entries' => ['STOCK_ENTRIES_READ', 'STOCK_ENTRIES_UPDATE'],
			'Stock journal' => ['STOCK_JOURNAL_READ'],
		],
		'Shopping' => [
			'Shopping permissions' => [
				'SHOPPINGLIST', 'SHOPPINGLIST_VIEW', 'SHOPPINGLIST_ITEMS_ADD',
				'SHOPPINGLIST_ITEMS_DELETE',
			],
			'Shopping lists' => [
				'SHOPPING_LISTS_READ', 'SHOPPING_LISTS_CREATE', 'SHOPPING_LISTS_UPDATE',
				'SHOPPING_LISTS_DELETE', 'SHOPPING_LISTS_PRINT',
			],
			'Shopping list items' => [
				'SHOPPING_LIST_ITEMS_READ', 'SHOPPING_LIST_ITEMS_CREATE', 'SHOPPING_LIST_ITEMS_UPDATE',
				'SHOPPING_LIST_ITEMS_DELETE',
			],
		],
		'Recipes and meal plan' => [
			'Recipe permissions' => ['RECIPES', 'RECIPES_VIEW'],
			'Recipes' => ['RECIPES_READ', 'RECIPES_CREATE', 'RECIPES_UPDATE', 'RECIPES_DELETE'],
			'Recipe ingredients' => [
				'RECIPE_INGREDIENTS_READ', 'RECIPE_INGREDIENTS_CREATE', 'RECIPE_INGREDIENTS_UPDATE',
				'RECIPE_INGREDIENTS_DELETE',
			],
			'Nested recipes' => [
				'RECIPE_NESTINGS_READ', 'RECIPE_NESTINGS_CREATE', 'RECIPE_NESTINGS_UPDATE',
				'RECIPE_NESTINGS_DELETE',
			],
			'Recipe pictures' => ['RECIPE_PICTURES_READ', 'RECIPE_PICTURES_CREATE', 'RECIPE_PICTURES_DELETE'],
			'Meal plan' => ['RECIPES_MEALPLAN', 'MEALPLAN_VIEW'],
			'Meal plan entries' => [
				'MEAL_PLAN_ENTRIES_READ', 'MEAL_PLAN_ENTRIES_CREATE', 'MEAL_PLAN_ENTRIES_UPDATE',
				'MEAL_PLAN_ENTRIES_DELETE',
			],
			'Meal plan sections' => [
				'MEAL_PLAN_SECTIONS_READ', 'MEAL_PLAN_SECTIONS_CREATE', 'MEAL_PLAN_SECTIONS_UPDATE',
				'MEAL_PLAN_SECTIONS_DELETE',
			],
		],
		'Chores and tasks' => [
			'Chore permissions' => ['CHORES', 'CHORES_VIEW'],
			'Chores' => ['CHORES_READ', 'CHORES_CREATE', 'CHORES_UPDATE', 'CHORES_DELETE', 'CHORES_ASSIGN', 'CHORES_MERGE'],
			'Chore history' => ['CHORE_LOG_READ', 'CHORE_TRACK_EXECUTION', 'CHORE_UNDO_EXECUTION'],
			'Task permissions' => ['TASKS', 'TASKS_VIEW'],
			'Tasks' => [
				'TASKS_READ', 'TASKS_CREATE', 'TASKS_UPDATE',
				'TASKS_DELETE', 'TASKS_MARK_COMPLETED', 'TASKS_UNDO_EXECUTION',
			],
			'Task categories' => [
				'TASK_CATEGORIES_READ', 'TASK_CATEGORIES_CREATE', 'TASK_CATEGORIES_UPDATE',
				'TASK_CATEGORIES_DELETE',
			],
			'Calendar' => ['CALENDAR', 'CALENDAR_VIEW'],
		],
		'Equipment and batteries' => [
			'Equipment permissions' => ['EQUIPMENT', 'EQUIPMENT_VIEW'],
			'Equipment' => ['EQUIPMENT_READ', 'EQUIPMENT_CREATE', 'EQUIPMENT_UPDATE', 'EQUIPMENT_DELETE'],
			'Equipment manuals' => ['EQUIPMENT_MANUALS_READ', 'EQUIPMENT_MANUALS_CREATE', 'EQUIPMENT_MANUALS_DELETE'],
			'Battery permissions' => ['BATTERIES', 'BATTERIES_VIEW'],
			'Batteries' => ['BATTERIES_READ', 'BATTERIES_CREATE', 'BATTERIES_UPDATE', 'BATTERIES_DELETE'],
			'Charge cycles' => ['BATTERY_CHARGE_CYCLES_READ', 'BATTERIES_TRACK_CHARGE_CYCLE', 'BATTERIES_UNDO_CHARGE_CYCLE'],
		],
		'Custom fields and entities' => [
			'Custom field definitions' => ['USERFIELDS_READ', 'USERFIELDS_CREATE', 'USERFIELDS_UPDATE', 'USERFIELDS_DELETE'],
			'Custom field values' => ['USERFIELD_VALUES_UPDATE'],
			'Custom field files' => ['USERFILES_CREATE', 'USERFILES_DELETE'],
			'Custom entity definitions' => [
				'USERENTITIES_READ', 'USERENTITIES_CREATE', 'USERENTITIES_UPDATE',
				'USERENTITIES_DELETE',
			],
			'Custom entity records' => [
				'USEROBJECTS_READ', 'USEROBJECTS_CREATE', 'USEROBJECTS_UPDATE',
				'USEROBJECTS_DELETE',
			],
		],
		'Medication' => [
			'Consumption presets' => [
				'CONSUMPTION_PRESETS_READ', 'CONSUMPTION_PRESETS_CREATE', 'CONSUMPTION_PRESETS_UPDATE',
				'CONSUMPTION_PRESETS_DELETE',
			],
			'Preset shares' => [
				'CONSUMPTION_SHARES_READ', 'CONSUMPTION_SHARES_CREATE', 'CONSUMPTION_SHARES_UPDATE',
				'CONSUMPTION_SHARES_DELETE',
			],
			'Refills' => ['CONSUMPTION_REFILLS_READ', 'CONSUMPTION_REFILLS_CREATE', 'CONSUMPTION_REFILLS_UPDATE'],
			'Consumption events' => ['CONSUMPTION_EVENTS_READ', 'CONSUMPTION_EVENTS_UPDATE', 'CONSUMPTION_EVENTS_DELETE'],
			'Consumption mappings' => [
				'CONSUMPTION_MAPPINGS_READ', 'CONSUMPTION_MAPPINGS_UPDATE', 'CONSUMPTION_MAPPINGS_DELETE',
			],
		],
		'Labels' => [
			'Label administration' => ['LABELS_ADMIN'],
			'Printing' => ['LABELS_PRINT', 'LABEL_JOBS_CANCEL', 'LABEL_JOBS_REPRINT', 'LABEL_ARTIFACTS_PROMOTE'],
			'Label printers' => [
				'LABEL_PRINTERS_READ', 'LABEL_PRINTERS_CREATE', 'LABEL_PRINTERS_UPDATE',
				'LABEL_PRINTERS_DELETE',
			],
			'Printer status' => ['LABEL_PRINTER_STATUS_READ'],
			'Printer drivers' => ['LABEL_DRIVERS_READ'],
			'Label workers' => ['LABEL_WORKERS_READ', 'LABEL_WORKERS_CREATE', 'LABEL_WORKERS_UPDATE'],
			'Worker capabilities' => ['LABEL_WORKER_CAPABILITIES_READ'],
			'Label templates' => ['LABEL_TEMPLATES_READ', 'LABEL_TEMPLATES_CREATE', 'LABEL_TEMPLATES_UPDATE'],
			'Template versions' => ['LABEL_TEMPLATE_VERSIONS_READ'],
			'Label assets' => ['LABEL_ASSETS_READ', 'LABEL_ASSETS_CREATE'],
			'Media profiles' => ['LABEL_MEDIA_PROFILES_READ'],
			'Render requests' => ['LABEL_RENDER_REQUESTS_READ'],
			'Print jobs' => ['PRINT_JOBS_READ'],
			'Print attempts' => ['PRINT_ATTEMPTS_READ'],
			'Print evidence' => ['PRINT_EVIDENCE_READ'],
		],
	];

	private const ACCOUNT_GRANTS = ['USER_ACCOUNTS_READ', ...User::GRANT_READS];
	private const GROUP_FORM = ['GROUPS_READ', 'USER_ACCOUNTS_READ', 'ROLES_READ', 'PERMISSIONS_READ'];
	private const PRODUCT_FORM = [...StockController::PRODUCTS_READS, 'PRODUCT_BARCODES_READ'];
	private const BARCODE_FORM = [
		'PRODUCT_BARCODES_READ', 'PRODUCTS_READ', 'STORES_READ', 'QUANTITY_UNITS_READ', 'QUANTITY_UNIT_CONVERSIONS_READ'
	];
	private const LOCATION_FORM = ['LOCATIONS_READ', 'STORAGE_CLASSES_READ', 'QUANTITY_UNITS_READ'];
	private const CONVERSION_FORM = ['QUANTITY_UNIT_CONVERSIONS_READ', 'PRODUCTS_READ', 'QUANTITY_UNITS_READ'];
	private const RECIPE_FORM = ['RECIPES_READ', 'PRODUCTS_READ', 'QUANTITY_UNITS_READ', 'QUANTITY_UNIT_CONVERSIONS_READ'];
	private const CHORE_FORM = ['CHORES_READ', 'PRODUCTS_READ', 'USER_ACCOUNTS_READ'];
	private const TASK_FORM = ['TASKS_READ', 'TASK_CATEGORIES_READ', 'USER_ACCOUNTS_READ'];
	// The page lists workers, printers and drivers. Saving a printer also checks media and assets.
	private const PRINTER_FORM = [...LabelPermissions::PRINTER_READS, 'LABEL_MEDIA_PROFILES_READ', 'LABEL_ASSETS_READ'];

	// Suggest the reads needed to open the corresponding form. A write with
	// known IDs can work without these lookups. Never merge them into saved grants.
	private const PERMISSION_READS = [
		'USER_ACCOUNTS_UPDATE' => ['USER_ACCOUNTS_READ'],
		'USER_PERMISSIONS_UPDATE' => self::ACCOUNT_GRANTS,
		'USER_ROLES_UPDATE' => self::ACCOUNT_GRANTS,
		'ROLES_CREATE' => ['ROLES_READ'],
		'ROLES_UPDATE' => ['ROLES_READ'],
		'ROLES_DELETE' => ['ROLES_READ', 'ROLE_PERMISSIONS_READ', 'USER_ACCOUNTS_READ', 'PERMISSIONS_READ'],
		'ROLE_PERMISSIONS_UPDATE' => ['ROLES_READ', 'ROLE_PERMISSIONS_READ', 'PERMISSIONS_READ'],
		'GROUPS_CREATE' => ['GROUPS_READ'],
		'GROUPS_UPDATE' => self::GROUP_FORM,
		'GROUPS_DELETE' => self::GROUP_FORM,
		'GROUP_MEMBERS_UPDATE' => self::GROUP_FORM,
		'PRODUCTS_CREATE' => self::PRODUCT_FORM,
		'PRODUCTS_UPDATE' => [...self::PRODUCT_FORM, 'QUANTITY_UNIT_CONVERSIONS_READ', 'PRODUCT_SUBSTITUTIONS_READ'],
		'PRODUCTS_DELETE' => ['PRODUCTS_READ'],
		'PRODUCT_BARCODES_CREATE' => self::BARCODE_FORM,
		'PRODUCT_BARCODES_UPDATE' => self::BARCODE_FORM,
		'PRODUCT_BARCODES_DELETE' => ['PRODUCT_BARCODES_READ'],
		'PRODUCT_GROUPS_CREATE' => ['PRODUCT_GROUPS_READ'],
		'PRODUCT_GROUPS_UPDATE' => ['PRODUCT_GROUPS_READ'],
		'PRODUCT_GROUPS_DELETE' => ['PRODUCT_GROUPS_READ'],
		'LOCATIONS_CREATE' => self::LOCATION_FORM,
		'LOCATIONS_UPDATE' => self::LOCATION_FORM,
		'LOCATIONS_DELETE' => ['LOCATIONS_READ'],
		'QUANTITY_UNITS_CREATE' => ['QUANTITY_UNITS_READ'],
		'QUANTITY_UNITS_UPDATE' => ['QUANTITY_UNITS_READ', 'QUANTITY_UNIT_CONVERSIONS_READ'],
		'QUANTITY_UNITS_DELETE' => ['QUANTITY_UNITS_READ'],
		'QUANTITY_UNIT_CONVERSIONS_CREATE' => self::CONVERSION_FORM,
		'QUANTITY_UNIT_CONVERSIONS_UPDATE' => self::CONVERSION_FORM,
		'QUANTITY_UNIT_CONVERSIONS_DELETE' => ['QUANTITY_UNIT_CONVERSIONS_READ'],
		'STORES_CREATE' => ['STORES_READ'],
		'STORES_UPDATE' => ['STORES_READ'],
		'STORES_DELETE' => ['STORES_READ'],
		'STORAGE_CLASSES_CREATE' => ['STORAGE_CLASSES_READ'],
		'STORAGE_CLASSES_UPDATE' => ['STORAGE_CLASSES_READ'],
		'STORAGE_CLASSES_DELETE' => ['STORAGE_CLASSES_READ'],
		'PRODUCT_SUBSTITUTIONS_CREATE' => ['PRODUCT_SUBSTITUTIONS_READ', 'PRODUCTS_READ'],
		'PRODUCT_SUBSTITUTIONS_UPDATE' => ['PRODUCT_SUBSTITUTIONS_READ'],
		'PRODUCT_SUBSTITUTIONS_DELETE' => ['PRODUCT_SUBSTITUTIONS_READ'],
		'PRODUCT_MINIMUM_STOCK_CREATE' => ['PRODUCT_MINIMUM_STOCK_READ'],
		'PRODUCT_MINIMUM_STOCK_UPDATE' => ['PRODUCT_MINIMUM_STOCK_READ'],
		'PRODUCT_MINIMUM_STOCK_DELETE' => ['PRODUCT_MINIMUM_STOCK_READ'],
		'MQTT_PRODUCT_ENTITIES_CREATE' => ['MQTT_PRODUCT_ENTITIES_READ'],
		'MQTT_PRODUCT_ENTITIES_UPDATE' => ['MQTT_PRODUCT_ENTITIES_READ'],
		'MQTT_PRODUCT_ENTITIES_DELETE' => ['MQTT_PRODUCT_ENTITIES_READ'],
		'STOCK_PURCHASE' => StockController::BOOKING_WITH_STORE_READS,
		'STOCK_CONSUME' => StockController::BOOKING_READS,
		'STOCK_OPEN' => StockController::BOOKING_READS,
		'STOCK_TRANSFER' => StockController::BOOKING_READS,
		'STOCK_INVENTORY' => StockController::BOOKING_WITH_STORE_READS,
		'STOCK_ENTRIES_UPDATE' => ['STOCK_ENTRIES_READ', 'PRODUCTS_READ', 'LOCATIONS_READ', 'STORES_READ'],
		'SHOPPING_LISTS_CREATE' => ['SHOPPING_LISTS_READ'],
		'SHOPPING_LISTS_UPDATE' => ['SHOPPING_LISTS_READ'],
		'SHOPPING_LISTS_PRINT' => ['SHOPPING_LIST_ITEMS_READ'],
		// ADR-0050 permits the shopping picker to show barcodes without general catalog access.
		'SHOPPING_LIST_ITEMS_CREATE' => StockController::SHOPPING_LIST_READS,
		'SHOPPING_LIST_ITEMS_UPDATE' => StockController::SHOPPING_LIST_READS,
		'SHOPPING_LIST_ITEMS_DELETE' => StockController::SHOPPING_LIST_READS,
		'RECIPES_CREATE' => self::RECIPE_FORM,
		'RECIPES_UPDATE' => RecipesController::OVERVIEW_READS,
		'RECIPES_DELETE' => RecipesController::OVERVIEW_READS,
		'RECIPE_INGREDIENTS_CREATE' => [...self::RECIPE_FORM, 'PRODUCT_BARCODES_READ'],
		'RECIPE_INGREDIENTS_UPDATE' => [...self::RECIPE_FORM, 'PRODUCT_BARCODES_READ', 'RECIPE_INGREDIENTS_READ'],
		'RECIPE_INGREDIENTS_DELETE' => RecipesController::OVERVIEW_READS,
		'RECIPE_NESTINGS_CREATE' => RecipesController::OVERVIEW_READS,
		'RECIPE_NESTINGS_UPDATE' => RecipesController::OVERVIEW_READS,
		'RECIPE_NESTINGS_DELETE' => RecipesController::OVERVIEW_READS,
		'MEAL_PLAN_ENTRIES_CREATE' => RecipesController::MEAL_PLAN_READS,
		'MEAL_PLAN_ENTRIES_UPDATE' => RecipesController::MEAL_PLAN_READS,
		'MEAL_PLAN_ENTRIES_DELETE' => RecipesController::MEAL_PLAN_READS,
		'MEAL_PLAN_SECTIONS_CREATE' => ['MEAL_PLAN_SECTIONS_READ'],
		'MEAL_PLAN_SECTIONS_UPDATE' => ['MEAL_PLAN_SECTIONS_READ'],
		'CHORES_CREATE' => self::CHORE_FORM,
		'CHORES_UPDATE' => self::CHORE_FORM,
		'CHORES_DELETE' => ['CHORES_READ'],
		'TASKS_CREATE' => self::TASK_FORM,
		'TASKS_UPDATE' => self::TASK_FORM,
		'TASKS_DELETE' => ['TASKS_READ', 'TASK_CATEGORIES_READ'],
		'TASK_CATEGORIES_CREATE' => ['TASK_CATEGORIES_READ'],
		'TASK_CATEGORIES_UPDATE' => ['TASK_CATEGORIES_READ'],
		'EQUIPMENT_CREATE' => ['EQUIPMENT_READ'],
		'EQUIPMENT_UPDATE' => ['EQUIPMENT_READ'],
		'EQUIPMENT_DELETE' => ['EQUIPMENT_READ'],
		'BATTERIES_CREATE' => ['BATTERIES_READ'],
		'BATTERIES_UPDATE' => ['BATTERIES_READ'],
		'BATTERIES_DELETE' => ['BATTERIES_READ'],
		'BATTERIES_TRACK_CHARGE_CYCLE' => ['BATTERIES_READ'],
		'BATTERIES_UNDO_CHARGE_CYCLE' => ['BATTERIES_READ'],
		'USERFIELDS_CREATE' => ['USERENTITIES_READ'],
		'USERFIELDS_UPDATE' => GenericEntityController::FIELD_READS,
		'USERENTITIES_UPDATE' => ['USERENTITIES_READ'],
		'USEROBJECTS_CREATE' => GenericEntityController::FIELD_READS,
		'USEROBJECTS_UPDATE' => GenericEntityController::OBJECT_READS,
		'CONSUMPTION_PRESETS_CREATE' => ['CONSUMPTION_PRESETS_READ'],
		'CONSUMPTION_PRESETS_UPDATE' => ['CONSUMPTION_PRESETS_READ'],
		'CONSUMPTION_PRESETS_DELETE' => ['CONSUMPTION_PRESETS_READ'],
		'CONSUMPTION_SHARES_CREATE' => ['CONSUMPTION_PRESETS_READ'],
		'CONSUMPTION_SHARES_UPDATE' => ['CONSUMPTION_PRESETS_READ'],
		'CONSUMPTION_SHARES_DELETE' => ['CONSUMPTION_PRESETS_READ'],
		'CONSUMPTION_REFILLS_CREATE' => ['CONSUMPTION_PRESETS_READ', 'CONSUMPTION_REFILLS_READ'],
		'CONSUMPTION_REFILLS_UPDATE' => ['CONSUMPTION_PRESETS_READ', 'CONSUMPTION_REFILLS_READ'],
		'CONSUMPTION_EVENTS_UPDATE' => ['CONSUMPTION_EVENTS_READ', 'CONSUMPTION_PRESETS_READ'],
		'CONSUMPTION_EVENTS_DELETE' => ['CONSUMPTION_PRESETS_READ'],
		'CONSUMPTION_MAPPINGS_UPDATE' => ['CONSUMPTION_PRESETS_READ'],
		'CONSUMPTION_MAPPINGS_DELETE' => ['CONSUMPTION_PRESETS_READ'],
		'LABEL_PRINTERS_CREATE' => self::PRINTER_FORM,
		'LABEL_PRINTERS_UPDATE' => self::PRINTER_FORM,
		'LABEL_PRINTERS_DELETE' => LabelPermissions::PRINTER_READS,
		'LABEL_WORKERS_CREATE' => LabelPermissions::PRINTER_READS,
		'LABEL_WORKERS_UPDATE' => LabelPermissions::PRINTER_READS,
		'LABEL_TEMPLATES_CREATE' => LabelPermissions::EDITOR_READS,
		'LABEL_TEMPLATES_UPDATE' => LabelPermissions::EDITOR_READS,
	];

	/**
	 * The caller decides who can view the catalog. Each entry lists only its
	 * own suggested reads. A bundle includes every descendant except itself.
	 *
	 * @return array<string, array{id: int, parent: ?int, label: string, feature: string,
	 *     resource: string, requires: list<string>, includes: list<string>}>
	 */
	public static function Entries(string $locale = ''): array
	{
		$local = LocalizationService::GetInstance($locale);
		$english = LocalizationService::GetInstance('en');
		$groups = [];
		foreach (self::PERMISSION_GROUPS as $feature => $resources)
		{
			foreach ($resources as $resource => $names)
			{
				$group = [$local->__t($feature), $local->__t($resource)];
				foreach ($names as $name)
				{
					$groups[$name] = $group;
				}
			}
		}

		$rows = DatabaseService::GetInstance()->ExecuteDbQuery('
			SELECT p.id, p.name, p.parent, t.name AS included
			FROM permission_hierarchy p JOIN permission_tree t ON t.id = p.id
			ORDER BY p.name COLLATE "C", t.name COLLATE "C"');
		$entries = [];
		foreach ($rows->fetchAll(\PDO::FETCH_ASSOC) as $row)
		{
			$name = $row['name'];
			if (!isset($entries[$name]))
			{
				[$feature, $resource] = $groups[$name] ?? [$local->__t('Other permissions'), $local->__t('Other permissions')];
				$label = $local->__t($name);
				$entries[$name] = [
					'id' => (int)$row['id'],
					'parent' => $row['parent'] === null ? null : (int)$row['parent'],
					'label' => $label === $name || $label === '' ? $english->__t($name) : $label,
					'feature' => $feature,
					'resource' => $resource,
					'requires' => self::PERMISSION_READS[$name] ?? [],
					'includes' => []
				];
			}
			if ($row['included'] !== $name)
			{
				$entries[$name]['includes'][] = $row['included'];
			}
		}

		return $entries;
	}

	/** Read and view bundles may include writes. Offer only their read leaves. */
	public static function KeyPresets(array $catalog): array
	{
		$presets = ['read' => []];
		foreach ($catalog as $name => $entry)
		{
			if (!$entry['includes'] && preg_match('/_(READ|VIEW)$/D', $name))
			{
				$presets['read'][] = $entry['id'];
			}
		}
		foreach (self::PERMISSION_KEY_PRESETS as $preset => $names)
		{
			$presets[$preset] = array_map(static fn ($name) => $catalog[$name]['id'], $names);
		}
		return $presets;
	}

	/** Group the catalog without changing the parent links used to resolve grants. */
	public static function Editor(): array
	{
		$catalog = self::Entries();
		$groups = [];
		foreach ($catalog as $name => $entry)
		{
			$groups[$entry['feature']][$entry['resource']][] = $name;
		}
		return ['catalog' => $catalog, 'permissionGroups' => $groups];
	}
}
