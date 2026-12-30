<?php

namespace Victual\Controllers;

use Victual\Controllers\Users\User;
use Victual\Services\UserfieldsService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Slim route controller for the user-defined entity system views: userfields
 * (custom fields on built-in entities), userentities (user-defined entity types)
 * and userobjects (instances of those user-defined entities).
 */
class GenericEntityController extends BaseController
{
	// The field picker lists custom entity names. The object pages also render the
	// entity's caption and field definitions. The sidebar uses these same checks.
	public const FIELD_READS = [User::PERMISSION_USERFIELDS_READ, User::PERMISSION_USERENTITIES_READ];
	public const OBJECT_READS = [User::PERMISSION_USEROBJECTS_READ, ...self::FIELD_READS];

	private static function Check(Request $request, string ...$permissions): void
	{
		foreach ($permissions as $permission)
		{
			User::CheckPermission($request, $permission);
		}
	}

	/**
	 * Serves the userentities list view (route GET /userentities).
	 */
	public function UserentitiesList(Request $request, Response $response, array $args)
	{
		self::Check($request, User::PERMISSION_USERENTITIES_READ);

		return $this->RenderPage($response, 'userentities', [
			'mayReadFields' => User::HasPermissions(...self::FIELD_READS),
			'mayCreate' => User::HasPermissions(User::PERMISSION_USERENTITIES_CREATE),
			'mayUpdate' => User::HasPermissions(User::PERMISSION_USERENTITIES_UPDATE),
			'mayDelete' => User::HasPermissions(User::PERMISSION_USERENTITIES_DELETE),
			'userentities' => $this->DB->userentities()->orderBy('name', 'COLLATE NOCASE')
		]);
	}

	/**
	 * Serves the userentity create/edit form (route GET /userentity/{userentityId}).
	 *
	 * @param array $args Route arguments; userentityId is either a userentity id or the literal 'new' for create mode
	 */
	public function UserentityEditForm(Request $request, Response $response, array $args)
	{
		if ($args['userentityId'] === 'new')
		{
			self::Check($request, User::PERMISSION_USERENTITIES_CREATE);
			return $this->RenderPage($response, 'userentityform', [
				'mode' => 'create'
			]);
		}
		else
		{
			self::Check($request, User::PERMISSION_USERENTITIES_UPDATE, User::PERMISSION_USERENTITIES_READ);
			return $this->RenderPage($response, 'userentityform', [
				'mode' => 'edit',
				'userentity' => $this->DB->userentities($args['userentityId'])
			]);
		}
	}

	/**
	 * Serves the userfield create/edit form (route GET /userfield/{userfieldId}).
	 *
	 * @param array $args Route arguments; userfieldId is either a userfield id or the literal 'new' for create mode
	 */
	public function UserfieldEditForm(Request $request, Response $response, array $args)
	{
		if ($args['userfieldId'] === 'new')
		{
			self::Check($request, User::PERMISSION_USERFIELDS_CREATE, User::PERMISSION_USERENTITIES_READ);
			return $this->RenderPage($response, 'userfieldform', [
				'mode' => 'create',
				'userfieldTypes' => UserfieldsService::GetInstance()->GetFieldTypes(),
				'entities' => UserfieldsService::GetInstance()->GetEntities()
			]);
		}
		else
		{
			self::Check($request, User::PERMISSION_USERFIELDS_UPDATE, ...self::FIELD_READS);
			return $this->RenderPage($response, 'userfieldform', [
				'mode' => 'edit',
				'userfield' => UserfieldsService::GetInstance()->GetField($args['userfieldId']),
				'userfieldTypes' => UserfieldsService::GetInstance()->GetFieldTypes(),
				'entities' => UserfieldsService::GetInstance()->GetEntities()
			]);
		}
	}

	/**
	 * Serves the userfields list view (route GET /userfields).
	 */
	public function UserfieldsList(Request $request, Response $response, array $args)
	{
		self::Check($request, ...self::FIELD_READS);

		return $this->RenderPage($response, 'userfields', [
			'mayCreate' => User::HasPermissions(User::PERMISSION_USERFIELDS_CREATE),
			'mayUpdate' => User::HasPermissions(User::PERMISSION_USERFIELDS_UPDATE),
			'mayDelete' => User::HasPermissions(User::PERMISSION_USERFIELDS_DELETE),
			'userfields' => UserfieldsService::GetInstance()->GetAllFields(),
			'entities' => UserfieldsService::GetInstance()->GetEntities()
		]);
	}

	/**
	 * Serves the userobject create/edit form (route GET /userobject/{userentityName}/{userobjectId}).
	 *
	 * @param array $args Route arguments; userentityName selects the userentity,
	 *                    userobjectId is either a userobject id or the literal 'new' for create mode
	 */
	public function UserobjectEditForm(Request $request, Response $response, array $args)
	{
		// Saving the row and saving its values are separate API calls. Check both
		// before offering a form that would otherwise save only the first half.
		$creating = $args['userobjectId'] === 'new';
		User::CheckPermission($request, User::PERMISSION_USERFIELD_VALUES_UPDATE);
		if ($creating)
		{
			self::Check($request, User::PERMISSION_USEROBJECTS_CREATE, ...self::FIELD_READS);
		}
		else
		{
			self::Check($request, User::PERMISSION_USEROBJECTS_UPDATE, ...self::OBJECT_READS);
		}

		$userentity = $this->DB->userentities()->where('name = :1', $args['userentityName'])->fetch();

		if ($creating)
		{
			return $this->RenderPage($response, 'userobjectform', [
				'userentity' => $userentity,
				'mode' => 'create',
				'userfields' => UserfieldsService::GetInstance()->GetFields('userentity-' . $args['userentityName'])
			]);
		}
		else
		{
			return $this->RenderPage($response, 'userobjectform', [
				'userentity' => $userentity,
				'mode' => 'edit',
				'userobject' => $this->DB->userobjects($args['userobjectId']),
				'userfields' => UserfieldsService::GetInstance()->GetFields('userentity-' . $args['userentityName'])
			]);
		}
	}

	/**
	 * Serves the userobjects list view for one userentity (route GET /userobjects/{userentityName}).
	 */
	public function UserobjectsList(Request $request, Response $response, array $args)
	{
		self::Check($request, ...self::OBJECT_READS);

		$userentity = $this->DB->userentities()->where('name = :1', $args['userentityName'])->fetch();

		return $this->RenderPage($response, 'userobjects', [
			'mayCreate' => User::HasPermissions(User::PERMISSION_USEROBJECTS_CREATE, User::PERMISSION_USERFIELD_VALUES_UPDATE),
			'mayUpdate' => User::HasPermissions(User::PERMISSION_USEROBJECTS_UPDATE, User::PERMISSION_USERFIELD_VALUES_UPDATE),
			'mayDelete' => User::HasPermissions(User::PERMISSION_USEROBJECTS_DELETE),
			'userentity' => $userentity,
			'userobjects' => $this->DB->userobjects()->where('userentity_id = :1', $userentity->id),
			'userfields' => UserfieldsService::GetInstance()->GetFields('userentity-' . $args['userentityName']),
			'userfieldValues' => UserfieldsService::GetInstance()->GetAllValues('userentity-' . $args['userentityName'])
		]);
	}
}
