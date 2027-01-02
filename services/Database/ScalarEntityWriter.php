<?php

namespace Victual\Services\Database;

use LessQL\Database;
use PDO;
use Victual\Services\DatabaseService;

final class ScalarEntityWriter
{
	private const OTHER_PRODUCT_COLUMNS = [
		'name', 'description', 'product_group_id', 'active', 'location_id', 'shopping_location_id',
		'qu_id_purchase', 'qu_id_stock', 'default_best_before_days', 'default_best_before_days_after_open',
		'default_best_before_days_after_freezing', 'default_best_before_days_after_thawing', 'picture_file_name',
		'enable_tare_weight_handling', 'not_check_stock_fulfillment_for_recipes', 'parent_product_id',
		'cumulate_min_stock_amount_of_sub_products', 'due_type', 'hide_on_stock_overview', 'default_stock_label_type',
		'should_not_be_frozen', 'treat_opened_as_out_of_stock', 'no_own_stock', 'default_consume_location_id',
		'move_on_open', 'qu_id_consume', 'auto_reprint_stock_label', 'qu_id_price', 'disable_open',
		'default_purchase_price_type', 'default_refill_location_id_from', 'default_refill_location_id_to',
		'default_shopping_list_id'
	];

	public static function CanCreateProduct(array $fields, bool $fromLookup = false): bool
	{
		$columns = array_keys($fields);
		if (array_intersect($columns, DomainResult::PRODUCT_NUMBER_COLUMNS) === []
			|| array_diff($columns, DomainResult::PRODUCT_NUMBER_COLUMNS, self::OTHER_PRODUCT_COLUMNS) !== [])
		{
			return false;
		}

		foreach ($fields as $value)
		{
			if ($value !== null && !is_scalar($value))
			{
				return false;
			}
			// Keep the plugin's LessQL behavior for strings JSONB cannot represent.
			// preg_match returns 1 for a NUL byte and false for invalid UTF-8.
			if ($fromLookup && is_string($value) && preg_match('/\x00/u', $value) !== 0)
			{
				return false;
			}
		}
		return true;
	}

	/** Insert scalar product fields within the caller's transaction. */
	public static function CreateProduct(Database $db, array $fields): int
	{
		$database = DatabaseService::GetInstance();
		$pdo = $database->GetDbConnectionRaw();
		$mapping = DomainResult::ForProductNumbers($pdo);
		$write = $pdo->prepare('SELECT ok, code, context, payload FROM public.create_product_with_numbers(?::jsonb)');
		$write->execute([self::FieldsJson($db, $fields)]);
		$id = $mapping->RequireEntityId($write->fetchAll(PDO::FETCH_ASSOC));
		self::MarkEntityWritten($database);
		return $id;
	}

	public static function FieldsJson(Database $db, array $fields): string
	{
		// Plugin fields can share a reference. Formatting them in place would
		// also change the values returned to the caller.
		$formatted = [];
		foreach ($fields as $column => $value)
		{
			// LessQL quotes booleans as 0/1 and formats floats before quoting them.
			$formatted[$column] = is_bool($value) ? (int)$value : $db->format($value);
		}
		return json_encode($formatted, JSON_THROW_ON_ERROR);
	}

	public static function MarkEntityWritten(DatabaseService $database): void
	{
		if (!$database->IsBookkeeping())
		{
			$database->MarkDbChanged();
			$database->MarkDataChanged();
		}
	}
}
