<?php

namespace Victual\Services;

/** Validates report parameters and returns spending rows from PostgreSQL. */
class StockReportsService extends BaseService
{
	const GROUP_BY_PRODUCT = 'product';
	const GROUP_BY_PRODUCTGROUP = 'productgroup';
	const GROUP_BY_STORE = 'store';

	/**
	 * Sums amount * price from the price history, excluding self-production bookings.
	 *
	 * @param string|null $startDate ISO date, inclusive lower bound of the range. Ignored
	 * unless both dates are valid. The default starts on the first day of the current month.
	 * @param string|null $endDate ISO date, inclusive upper bound. The default has no upper bound.
	 * @param string $groupBy One of 'product', 'productgroup' or 'store'; anything else
	 * is treated as 'product'.
	 * @param string|int|null $productGroup A product group id, 'ungrouped' or 'all';
	 * only applied when $groupBy is 'product'.
	 * @return object[] Rows of {id, name, total}, plus {group_id, group_name} when
	 * grouped by product.
	 */
	public function GetSpendings($startDate, $endDate, string $groupBy = self::GROUP_BY_PRODUCT, $productGroup = null): array
	{
		if ($startDate === null || $endDate === null || !IsIsoDate($startDate) || !IsIsoDate($endDate))
		{
			$startDate = date('Y-m-01');
			$endDate = null;
		}

		if (!in_array($groupBy, [self::GROUP_BY_PRODUCT, self::GROUP_BY_PRODUCTGROUP, self::GROUP_BY_STORE], true))
		{
			$groupBy = self::GROUP_BY_PRODUCT;
		}

		$byProduct = $groupBy === self::GROUP_BY_PRODUCT;
		$filterByGroup = $byProduct && ($productGroup === 'ungrouped' || filter_var($productGroup, FILTER_VALIDATE_INT) !== false);
		$productGroupId = $filterByGroup && $productGroup !== 'ungrouped' ? intval($productGroup) : null;
		$columns = $byProduct ? 'id, name, group_id, group_name, total' : 'id, name, total';

		return DatabaseService::GetInstance()->ExecuteDbQuery(
			"SELECT $columns FROM public.stock_spendings(?, ?, ?, ?, ?) ORDER BY name COLLATE public.nocase",
			[$startDate, $endDate, $groupBy, (int)$filterByGroup, $productGroupId]
		)->fetchAll(\PDO::FETCH_OBJ);
	}
}
