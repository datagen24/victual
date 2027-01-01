<?php

namespace Victual\Controllers\Users;

use Psr\Http\Message\ServerRequestInterface as Request;
use Victual\Controllers\Api\EInvalidApiQuery;
use Victual\Services\PermissionSourcesService;

/** The page and the API disclose the same grant paths, including group membership. */
final class PermissionSourcePolicy
{
	public const READS = [...User::GRANT_READS, User::PERMISSION_USER_ACCOUNTS_READ, User::PERMISSION_GROUPS_READ];

	public static function Explain(Request $request, array $args): array
	{
		foreach (self::READS as $read)
		{
			User::CheckPermission($request, $read);
		}

		$extra = match ($args['kind'])
		{
			'user' => null,
			'key' => User::PERMISSION_API_KEYS_READ,
			'service' => User::PERMISSION_SERVICE_ACCOUNTS_MANAGE,
			'oauth' => User::PERMISSION_AUTH_AUDIT_VIEW,
			default => throw new EInvalidApiQuery('Unknown permission source')
		};
		if ($extra !== null)
		{
			User::CheckPermission($request, $extra);
		}

		// The HTML route does not run the API's integer path middleware.
		$id = filter_var($args['id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);
		if ($id === false)
		{
			throw new EInvalidApiQuery('Invalid permission source ID');
		}
		return PermissionSourcesService::GetInstance()->Explain($args['kind'], $id);
	}
}
