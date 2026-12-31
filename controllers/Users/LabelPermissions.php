<?php

namespace Victual\Controllers\Users;

use Psr\Http\Message\ServerRequestInterface as Request;
use Victual\Services\Labels\FieldCatalogue;

final class LabelPermissions
{
	public const CONFIGURATION_READS = [
		User::PERMISSION_LABEL_MEDIA_PROFILES_READ, User::PERMISSION_LABEL_DRIVERS_READ, User::PERMISSION_LABEL_ASSETS_READ
	];

	public const MONITOR_READS = [
		User::PERMISSION_PRINT_JOBS_READ, User::PERMISSION_PRINT_ATTEMPTS_READ, User::PERMISSION_LABEL_PRINTERS_READ,
		User::PERMISSION_LABEL_PRINTER_STATUS_READ, User::PERMISSION_LABEL_RENDER_REQUESTS_READ
	];

	public const PRINTER_READS = [
		User::PERMISSION_LABEL_WORKERS_READ, User::PERMISSION_LABEL_PRINTERS_READ, User::PERMISSION_LABEL_DRIVERS_READ
	];

	public const TEMPLATE_LIST_READS = [User::PERMISSION_LABEL_TEMPLATES_READ, User::PERMISSION_LABEL_TEMPLATE_VERSIONS_READ];

	public const EDITOR_READS = [
		...self::TEMPLATE_LIST_READS, ...self::CONFIGURATION_READS, User::PERMISSION_LABEL_PRINTERS_READ
	];

	public static function Check(Request $request, array $permissions): void
	{
		foreach ($permissions as $permission)
		{
			User::CheckPermission($request, $permission);
		}
	}

	/** Stock entry contexts and resolved labels include the product name. */
	public static function ContextReads(string $kind): array
	{
		$reads = [FieldCatalogue::DomainPermission($kind)];
		if ($kind === 'stock_entry')
		{
			$reads[] = User::PERMISSION_PRODUCTS_READ;
		}
		return $reads;
	}
}
