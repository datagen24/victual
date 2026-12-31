<?php

namespace Victual\Controllers\Api;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Victual\Controllers\Users\User;
use Victual\Services\GroupsService;
use Victual\Services\RolesService;

class GroupsApiController extends BaseApiController
{
	public function ListGroups(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_GROUPS_READ);
		return $this->ApiResponse($response, GroupsService::GetInstance()->GetGroups());
	}

	private function CheckDetailReads(Request $request): void
	{
		User::CheckPermission($request, User::PERMISSION_GROUPS_READ);
		User::CheckPermission($request, User::PERMISSION_USER_ACCOUNTS_READ);
		User::CheckPermission($request, User::PERMISSION_ROLES_READ);
	}

	public function GetGroup(Request $request, Response $response, array $args)
	{
		$this->CheckDetailReads($request);
		return $this->HandleApiCall($response, function () use ($response, $args)
		{
			return $this->ApiResponse($response, GroupsService::GetInstance()->GetGroup((int)$args['groupId']));
		});
	}

	private function Fields(Request $request): array
	{
		$body = $request->getParsedBody();
		if (!is_array($body) || !is_string($body['name'] ?? null) || (isset($body['description']) && !is_string($body['description']))
			|| array_diff(array_keys($body), ['name', 'description']))
		{
			throw new EInvalidApiQuery('Supply a group name and an optional description only');
		}
		return [$body['name'], $body['description'] ?? null];
	}

	public function CreateGroup(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_GROUPS_CREATE);
		return $this->HandleApiCall($response, function () use ($request, $response)
		{
			$id = GroupsService::GetInstance()->CreateGroup($request, ...$this->Fields($request));
			return $this->ApiResponse($response, ['created_object_id' => $id]);
		});
	}

	public function EditGroup(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_GROUPS_UPDATE);
		return $this->HandleApiCall($response, function () use ($request, $response, $args)
		{
			GroupsService::GetInstance()->EditGroup($request, (int)$args['groupId'], ...$this->Fields($request));
			return $this->EmptyApiResponse($response);
		});
	}

	public function SetMembers(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_GROUP_MEMBERS_UPDATE);
		return $this->HandleApiCall($response, function () use ($request, $response, $args)
		{
			GroupsService::GetInstance()->SetMembers($request, (int)$args['groupId'], RolesService::Ids($request->getParsedBody(), 'members'));
			return $this->EmptyApiResponse($response);
		});
	}

	public function PreviewMembers(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_GROUP_MEMBERS_UPDATE);
		GroupsService::CheckPreviewReads($request);
		return $this->HandleApiCall($response, function () use ($request, $response, $args)
		{
			$impact = GroupsService::GetInstance()->SetMembers($request, (int)$args['groupId'], RolesService::Ids($request->getParsedBody(), 'members'), true);
			return $this->ApiResponse($response, $impact);
		});
	}

	public function SetRoles(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_GROUPS_UPDATE);
		return $this->HandleApiCall($response, function () use ($request, $response, $args)
		{
			GroupsService::GetInstance()->SetRoles($request, (int)$args['groupId'], RolesService::Ids($request->getParsedBody(), 'roles'));
			return $this->EmptyApiResponse($response);
		});
	}

	public function PreviewRoles(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_GROUPS_UPDATE);
		GroupsService::CheckPreviewReads($request);
		return $this->HandleApiCall($response, function () use ($request, $response, $args)
		{
			$impact = GroupsService::GetInstance()->SetRoles($request, (int)$args['groupId'], RolesService::Ids($request->getParsedBody(), 'roles'), true);
			return $this->ApiResponse($response, $impact);
		});
	}

	public function DeleteGroup(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_GROUPS_DELETE);
		return $this->HandleApiCall($response, function () use ($request, $response, $args)
		{
			GroupsService::GetInstance()->DeleteGroup($request, (int)$args['groupId']);
			return $this->EmptyApiResponse($response);
		});
	}

	public function PreviewDelete(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_GROUPS_DELETE);
		GroupsService::CheckPreviewReads($request);
		return $this->HandleApiCall($response, function () use ($request, $response, $args)
		{
			$impact = GroupsService::GetInstance()->DeleteGroup($request, (int)$args['groupId'], true);
			return $this->ApiResponse($response, $impact);
		});
	}
}
