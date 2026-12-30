<?php

namespace Victual\Controllers\Users;

use Slim\Exception\HttpForbiddenException;
use Victual\Controllers\Api\EInvalidApiQuery;

/** Read policy for generic objects and their separately addressable userfields. */
class EntityReadPolicy
{
	/** Both stock lookups and the full meal plan product card expose this composite. */
	public const PRODUCT_DETAILS_READS = [
		User::PERMISSION_PRODUCTS_READ, User::PERMISSION_STOCK_ENTRIES_READ,
		User::PERMISSION_PRODUCT_BARCODES_READ, User::PERMISSION_QUANTITY_UNITS_READ,
		User::PERMISSION_LOCATIONS_READ, User::PERMISSION_PRODUCT_SUBSTITUTIONS_READ
	];

	const PERMISSIONS = [
		'label_workers' => User::PERMISSION_LABEL_WORKERS_READ,
		'label_drivers' => User::PERMISSION_LABEL_DRIVERS_READ,
		'label_worker_capabilities' => User::PERMISSION_LABEL_WORKER_CAPABILITIES_READ,
		'label_printers' => User::PERMISSION_LABEL_PRINTERS_READ,
		'label_printer_status' => User::PERMISSION_LABEL_PRINTER_STATUS_READ,
		'print_jobs' => User::PERMISSION_PRINT_JOBS_READ,
		'print_attempts' => User::PERMISSION_PRINT_ATTEMPTS_READ,
		'print_evidence' => User::PERMISSION_PRINT_EVIDENCE_READ,

		'products' => User::PERMISSION_PRODUCTS_READ,
		'product_barcodes' => User::PERMISSION_PRODUCT_BARCODES_READ,
		'locations' => User::PERMISSION_LOCATIONS_READ,
		'storage_classes' => User::PERMISSION_STORAGE_CLASSES_READ,
		'quantity_units' => User::PERMISSION_QUANTITY_UNITS_READ,
		'quantity_unit_conversions' => User::PERMISSION_QUANTITY_UNIT_CONVERSIONS_READ,
		'shopping_locations' => User::PERMISSION_STORES_READ,
		'product_groups' => User::PERMISSION_PRODUCT_GROUPS_READ,
		'product_groups_missing' => User::PERMISSION_PRODUCT_GROUPS_READ,
		'product_substitutions' => User::PERMISSION_PRODUCT_SUBSTITUTIONS_READ,
		'product_substitutions_resolved' => User::PERMISSION_PRODUCT_SUBSTITUTIONS_READ,
		'product_location_min_stock' => User::PERMISSION_PRODUCT_MINIMUM_STOCK_READ,
		'product_location_missing' => User::PERMISSION_PRODUCT_MINIMUM_STOCK_READ,
		'stock_log' => User::PERMISSION_STOCK_JOURNAL_READ,
		'stock' => User::PERMISSION_STOCK_ENTRIES_READ,
		'stock_current_locations' => User::PERMISSION_STOCK_ENTRIES_READ,
		'products_last_purchased' => User::PERMISSION_STOCK_ENTRIES_READ,
		'products_average_price' => User::PERMISSION_STOCK_ENTRIES_READ,
		'quantity_unit_conversions_resolved' => User::PERMISSION_QUANTITY_UNIT_CONVERSIONS_READ,
		'locations_resolved' => User::PERMISSION_LOCATIONS_READ,
		'product_groups_resolved' => User::PERMISSION_PRODUCT_GROUPS_READ,
		'product_barcodes_view' => User::PERMISSION_PRODUCT_BARCODES_READ,
		'mqtt_product_entities' => User::PERMISSION_MQTT_PRODUCT_ENTITIES_READ,
		'shopping_list' => User::PERMISSION_SHOPPING_LIST_ITEMS_READ,
		'shopping_lists' => User::PERMISSION_SHOPPING_LISTS_READ,
		'uihelper_shopping_list' => User::PERMISSION_SHOPPING_LIST_ITEMS_READ,
		'recipes' => User::PERMISSION_RECIPES_READ,
		'recipes_pos' => User::PERMISSION_RECIPE_INGREDIENTS_READ,
		'recipes_nestings' => User::PERMISSION_RECIPE_NESTINGS_READ,
		'recipes_pos_resolved' => User::PERMISSION_RECIPE_INGREDIENTS_READ,
		'meal_plan' => User::PERMISSION_MEAL_PLAN_ENTRIES_READ,
		'meal_plan_sections' => User::PERMISSION_MEAL_PLAN_SECTIONS_READ,
		'chores' => User::PERMISSION_CHORES_READ,
		'chores_log' => User::PERMISSION_CHORE_LOG_READ,
		'tasks' => User::PERMISSION_TASKS_READ,
		'task_categories' => User::PERMISSION_TASK_CATEGORIES_READ,
		'permission_hierarchy' => User::PERMISSION_PERMISSIONS_READ,
		'roles' => User::PERMISSION_ROLES_READ,
		'users' => User::PERMISSION_USER_ACCOUNTS_READ,
		'label_templates' => User::PERMISSION_LABEL_TEMPLATES_READ,
		'label_template_versions' => User::PERMISSION_LABEL_TEMPLATE_VERSIONS_READ,
		'label_assets' => User::PERMISSION_LABEL_ASSETS_READ,
		'label_media_profiles' => User::PERMISSION_LABEL_MEDIA_PROFILES_READ,
		'label_render_requests' => User::PERMISSION_LABEL_RENDER_REQUESTS_READ,
		'batteries' => User::PERMISSION_BATTERIES_READ,
		'battery_charge_cycles' => User::PERMISSION_BATTERY_CHARGE_CYCLES_READ,
		'equipment' => User::PERMISSION_EQUIPMENT_READ,
		'api_keys' => null,
		'userfields' => User::PERMISSION_USERFIELDS_READ,
		'userentities' => User::PERMISSION_USERENTITIES_READ,
		'userobjects' => User::PERMISSION_USEROBJECTS_READ,
	];

	/**
	 * Whether this policy knows the entity at all. Callers ask before Check(), so an entity
	 * that does not exist is the 400 the generic entity routes document rather than the
	 * exception below escaping HandleApiCall as a 500.
	 */
	public static function Covers(string $entity): bool
	{
		return str_starts_with($entity, 'userentity-') || array_key_exists($entity, self::PERMISSIONS);
	}

	/** Moving the definition moves every value, including plain text that has no file owner. */
	public static function CheckFieldMove($request, string $source, mixed $target): void
	{
		if (!is_string($target))
		{
			throw new EInvalidApiQuery('The target entity must be a string');
		}
		foreach ([$source, $target] as $entity)
		{
			// A null policy (api_keys) has no general read grant for the whole entity.
			if (array_key_exists($entity, self::PERMISSIONS) && self::PERMISSIONS[$entity] === null)
			{
				throw new HttpForbiddenException($request, 'Cannot move a userfield to or from this entity');
			}
			self::Check($request, $entity);
		}
	}

	public static function Check($request, string $entity): void
	{
		if (str_starts_with($entity, 'userentity-'))
		{
			// The data of a custom entity is its userfield values, stored under
			// 'userentity-<name>'; read them with the same grant as the row.
			User::CheckPermission($request, User::PERMISSION_USEROBJECTS_READ);
			return;
		}
		if (!array_key_exists($entity, self::PERMISSIONS))
		{
			throw new EInvalidApiQuery('Entity has no read policy');
		}
		if (self::PERMISSIONS[$entity] !== null)
		{
			User::CheckPermission($request, self::PERMISSIONS[$entity]);
		}
	}
}
