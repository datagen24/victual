<?php

namespace Victual\Controllers\Api;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Victual\Controllers\Users\User;
use Victual\Services\ServiceAccountsService;

class ServiceAccountsApiController extends BaseApiController
{
	private function Fields(Request $request, array $names): array
	{
		$body = $request->getParsedBody();
		if (!is_array($body) || array_diff(array_keys($body), $names))
		{
			throw new EInvalidApiQuery('Supply only the fields for this operation');
		}
		foreach ($names as $name)
		{
			$value = $body[$name] ?? null;
			$valid = match ($name)
			{
				'permissions' => is_array($value),
				'worker_id' => $value === null || (is_int($value) && $value > 0),
				'service_account_id', 'credential_id', 'version', 'from_version', 'to_version' => is_int($value) && $value > 0,
				default => is_string($value) && trim($value) !== '',
			};
			if (!$valid)
			{
				throw new EInvalidApiQuery('Missing or invalid field ' . $name);
			}
		}
		return $body;
	}

	public function Inventory(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_SERVICE_ACCOUNTS_MANAGE);
		return $this->ApiResponse($response, ServiceAccountsService::GetInstance()->GetInventory($request));
	}

	public function CreateAccount(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_SERVICE_ACCOUNTS_MANAGE);
		return $this->HandleApiCall($response, function () use ($request, $response)
		{
			$body = $this->Fields($request, ['name']);
			$result = ServiceAccountsService::GetInstance()->CreateAccount($request, $body['name']);
			return $this->ApiResponse($response, ['created_object_id' => $result]);
		});
	}

	public function IssueCredential(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_SERVICE_ACCOUNTS_MANAGE);
		return $this->HandleApiCall($response, function () use ($request, $response)
		{
			$body = $this->Fields($request, ['service_account_id', 'client_id', 'package', 'version', 'subject', 'worker_id']);
			$result = ServiceAccountsService::GetInstance()->IssueCredential($request, $body['service_account_id'], $body['client_id'], $body['package'], $body['version'], $body['subject'], $body['worker_id'] ?? null);
			return $this->ApiResponse($response, ['created_object_id' => $result]);
		});
	}

	public function CreateVersion(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_SERVICE_ACCOUNTS_MANAGE);
		return $this->HandleApiCall($response, function () use ($request, $response)
		{
			$body = $this->Fields($request, ['package', 'permissions']);
			$result = ServiceAccountsService::GetInstance()->CreateVersion($request, $body['package'], $body['permissions']);
			return $this->ApiResponse($response, ['version' => $result]);
		});
	}

	public function PreviewMove(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_SERVICE_ACCOUNTS_MANAGE);
		return $this->HandleApiCall($response, function () use ($request, $response)
		{
			$body = $this->Fields($request, ['credential_id', 'package', 'version']);
			$result = ServiceAccountsService::GetInstance()->MoveCredential($request, $body['credential_id'], $body['package'], $body['version'], true);
			return $this->ApiResponse($response, $result);
		});
	}

	public function MoveCredential(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_SERVICE_ACCOUNTS_MANAGE);
		return $this->HandleApiCall($response, function () use ($request, $response)
		{
			$body = $this->Fields($request, ['credential_id', 'package', 'version', 'confirmation']);
			$result = ServiceAccountsService::GetInstance()->MoveCredential($request, $body['credential_id'], $body['package'], $body['version'], false, $body['confirmation']);
			return $this->ApiResponse($response, $result);
		});
	}

	public function PreviewReduction(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_SERVICE_ACCOUNTS_MANAGE);
		return $this->HandleApiCall($response, function () use ($request, $response)
		{
			$body = $this->Fields($request, ['package', 'from_version', 'to_version']);
			$result = ServiceAccountsService::GetInstance()->NarrowVersion($request, $body['package'], $body['from_version'], $body['to_version'], true);
			return $this->ApiResponse($response, $result);
		});
	}

	public function NarrowVersion(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_SERVICE_ACCOUNTS_MANAGE);
		return $this->HandleApiCall($response, function () use ($request, $response)
		{
			$body = $this->Fields($request, ['package', 'from_version', 'to_version', 'confirmation']);
			$result = ServiceAccountsService::GetInstance()->NarrowVersion($request, $body['package'], $body['from_version'], $body['to_version'], false, $body['confirmation']);
			return $this->ApiResponse($response, $result);
		});
	}

	public function RevokeCredential(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_SERVICE_ACCOUNTS_MANAGE);
		return $this->HandleApiCall($response, function () use ($request, $response)
		{
			$body = $this->Fields($request, ['credential_id']);
			ServiceAccountsService::GetInstance()->RevokeCredential($request, $body['credential_id']);
			return $this->EmptyApiResponse($response);
		});
	}

	public function RevokeAccount(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_SERVICE_ACCOUNTS_MANAGE);
		return $this->HandleApiCall($response, function () use ($request, $response)
		{
			$body = $this->Fields($request, ['service_account_id']);
			ServiceAccountsService::GetInstance()->RevokeAccount($request, $body['service_account_id']);
			return $this->EmptyApiResponse($response);
		});
	}

	public function RetireVersion(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_SERVICE_ACCOUNTS_MANAGE);
		return $this->HandleApiCall($response, function () use ($request, $response)
		{
			$body = $this->Fields($request, ['package', 'version']);
			ServiceAccountsService::GetInstance()->RetireVersion($request, $body['package'], $body['version']);
			return $this->EmptyApiResponse($response);
		});
	}
}
