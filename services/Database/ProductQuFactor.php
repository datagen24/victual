<?php

namespace Victual\Services\Database;

use Victual\Services\DatabaseService;

final class ProductQuFactor
{
	/**
	 * Returns false when no row exists. A stored NULL or text factor is returned unchanged
	 * so each caller keeps its existing arithmetic and missing-conversion handling.
	 */
	public static function ReadRaw($productId, $fromQuId, $toQuId): string|false|null
	{
		$database = DatabaseService::GetInstance();
		$sql = $database->GetDialect()->GetName() === 'sqlite'
			? 'SELECT factor FROM cache__quantity_unit_conversions_resolved WHERE product_id = ? AND from_qu_id = ? AND to_qu_id = ?'
			: 'SELECT factor FROM public.product_qu_factor_raw(?, ?, ?)';

		return $database->ExecuteDbQuery($sql, [$productId, $fromQuId, $toQuId])->fetchColumn();
	}
}
