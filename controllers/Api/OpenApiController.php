<?php

namespace Victual\Controllers\Api;

use Victual\Controllers\Users\User;
use Victual\Services\ApiKeyService;
use Victual\Services\ApplicationService;
use Victual\Services\RolesService;
use Victual\Services\PermissionCatalog;
use Victual\Services\DatabaseService;
use Victual\Controllers\Users\PermissionSourcePolicy;
use Slim\Exception\HttpBadRequestException;
use Slim\Exception\HttpForbiddenException;
use Victual\Services\UsersService;
use Slim\Exception\HttpNotFoundException;
use Victual\Services\UserfieldsService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Serves the OpenAPI documentation endpoints (/api and /api/openapi/specification)
 * and the API key management pages (/manageapikeys) - a mix of API and view routes.
 */
class OpenApiController extends BaseApiController
{
	/**
	 * GET /manageapikeys - renders the API key management page; users without API_KEYS_READ only see
	 * their own keys. The optional integer query parameter "key" preselects a key.
	 */
	public function ApiKeysList(Request $request, Response $response, array $args)
	{
		$selectedKeyId = -1;
		if (isset($request->getQueryParams()['key']) && filter_var($request->getQueryParams()['key'], FILTER_VALIDATE_INT))
		{
			$selectedKeyId = $request->getQueryParams()['key'];
		}

		return $this->RenderApiKeysPage($response, $selectedKeyId);
	}

	/**
	 * Renders the manage-keys page, optionally highlighting one key and showing the
	 * plaintext of one that has just been created.
	 *
	 * @param int $selectedKeyId Row id to highlight, or -1
	 * @param string|null $newApiKey The plaintext of a key created by this request - the
	 *                               only moment it exists, since what is stored is a hash
	 * @param string|null $newApiKeyDescription That key's description, so the one-time
	 *                                          reveal says which key it is showing
	 * @param int|null $rotatedFromId The predecessor this key replaces, when the request
	 *                                that created it was a rotation rather than a plain
	 *                                "add" (issue #130)
	 * @param string $newApiKeyType That key's type, so the reveal can say it is an MCP key
	 */
	private function RenderApiKeysPage(Response $response, int $selectedKeyId, ?string $newApiKey = null, ?string $newApiKeyDescription = null, ?int $rotatedFromId = null, string $newApiKeyType = ApiKeyService::API_KEY_TYPE_DEFAULT, bool $replacedKey = false)
	{
		$apiKeys = $this->DB->api_keys()->where('key_type', ApiKeyService::USER_MANAGED_KEY_TYPES);
		if (!User::HasPermissions(User::PERMISSION_API_KEYS_READ))
		{
			$apiKeys = $apiKeys->where('user_id', VICTUAL_USER_ID);
		}

		$editor = PermissionCatalog::Editor();
		$admin = User::HasPermissions(User::PERMISSION_ADMIN);
		$users = $this->DB->users();
		$owners = [(int)VICTUAL_USER_ID => User::ResolvedPermissionNames((int)VICTUAL_USER_ID)];
		$canInspect = User::HasPermissions(...PermissionSourcePolicy::READS);
		$keyPermissions = [];
		$eligible = [];
		foreach ($apiKeys as $key)
		{
			if (!in_array($key->key_type, ApiKeyService::USER_ISSUED_KEY_TYPES, true))
			{
				continue;
			}
			$eligible[$key->user_id] = true;
			if ($key->scoped && ($key->user_id == VICTUAL_USER_ID || $canInspect))
			{
				$keyPermissions[$key->id] = ApiKeyService::GetInstance()->KeyPermissionIds($key->id);
			}
		}
		if ($admin)
		{
			foreach ($users as $user)
			{
				if ($user->disabled_at === null && ($user->kind === 'agent' || isset($eligible[$user->id])))
				{
					$owners[$user->id] = User::ResolvedPermissionNames((int)$user->id);
				}
			}
		}
		$roles = [];
		if (User::HasPermissions(User::PERMISSION_ROLES_READ, User::PERMISSION_ROLE_PERMISSIONS_READ))
		{
			$service = RolesService::GetInstance();
			foreach ($service->GetRoles() as $role)
			{
				$roles[] = ['name' => $role->name, 'permissions' => $service->GetPermissionIds((int)$role->id)];
			}
		}

		return $this->RenderPage($response, 'manageapikeys', [
			'permissionCatalog' => $editor['catalog'],
			'permissionGroups' => $editor['permissionGroups'],
			'ownerPermissions' => $owners,
			'keyPermissions' => $keyPermissions,
			'scopeRoles' => $roles,
			'replacedKey' => $replacedKey,
			'apiKeys' => $apiKeys,
			// Listing metadata or revoking a key cannot confer its owner's authority.
			'canIssueForOthers' => $admin,
			'canDeleteOthers' => User::HasPermissions(User::PERMISSION_API_KEYS_DELETE),
			'users' => $users,
			'selectedKeyId' => $selectedKeyId,
			'newApiKey' => $newApiKey,
			'newApiKeyDescription' => $newApiKeyDescription,
			'rotatedFromId' => $rotatedFromId,
			'newApiKeyType' => $newApiKeyType,
			'maxLifetimeDays' => (int)VICTUAL_API_KEY_MAX_LIFETIME_DAYS
		]);
	}

	/** Only the legacy create form may omit the scope choice. */
	private function Selection(Request $request, int $owner, bool $replace = false): ?array
	{
		$form = $request->getParsedBody() ?? [];
		$mode = array_key_exists('scoped', $form) ? $form['scoped'] : ($replace ? null : '0');
		if ($mode === '0' && !array_key_exists('permissions', $form))
		{
			return null;
		}

		$values = $form['permissions'] ?? [];
		if ($mode !== '1' || !is_array($values) || !array_is_list($values) || !$values)
		{
			throw new HttpBadRequestException($request);
		}
		$ids = [];
		foreach ($values as $value)
		{
			if (!is_string($value) || (string)(int)$value !== $value || (int)$value < 1 || isset($ids[$value]))
			{
				throw new HttpBadRequestException($request);
			}
			$ids[$value] = (int)$value;
		}
		$ids = array_values($ids);
		try
		{
			User::CheckMayGrant($request, $ids);
		}
		catch (EInvalidApiQuery $ex)
		{
			throw new HttpBadRequestException($request);
		}
		if ($owner != VICTUAL_USER_ID && array_diff(User::PermissionNamesGrantedBy($ids), User::ResolvedPermissionNames($owner)))
		{
			throw new HttpForbiddenException($request);
		}
		return $ids;
	}

	/**
	 * POST /manageapikeys/new - creates a new API key (optional "description",
	 * "expires_in_days", "key_type" - "default" or "mcp" - and "read_only" form parameters) and renders the manage-keys page showing it,
	 * once. A missing or non-numeric "expires_in_days" gets the configured maximum; a
	 * value outside [1, VICTUAL_API_KEY_MAX_LIFETIME_DAYS] is clamped rather than
	 * refused, since this is a view form rather than an API request (ApiKeyService's own
	 * ExpiryFor() does the clamping).
	 */
	public function CreateNewApiKey(Request $request, Response $response, array $args)
	{
		$postParams = $request->getParsedBody();
		$description = null;
		$lifetimeDays = null;

		if (is_array($postParams))
		{
			if (isset($postParams['description']))
			{
				$description = $postParams['description'];
			}

			if (isset($postParams['expires_in_days']) && filter_var($postParams['expires_in_days'], FILTER_VALIDATE_INT) !== false)
			{
				$lifetimeDays = (int)$postParams['expires_in_days'];
			}
		}

		// The two types a person may issue here (issue #208). Anything else posted - a
		// special-purpose type included - is a regular key, never an error and never the
		// type asked for: the calendar and label credentials have their own issuing paths.
		$keyType = ApiKeyService::API_KEY_TYPE_DEFAULT;
		$readOnly = false;
		if (is_array($postParams))
		{
			if (($postParams['key_type'] ?? null) === ApiKeyService::API_KEY_TYPE_MCP)
			{
				$keyType = ApiKeyService::API_KEY_TYPE_MCP;
			}

			$readOnly = in_array($postParams['read_only'] ?? null, ['1', 'on', 'true'], true);
		}

		$agent = is_array($postParams) && array_key_exists('agent_id', $postParams) ? $postParams['agent_id'] : '';
		if ($agent === '')
		{
			$newApiKey = RolesService::GetInstance()->WithGrantLock(function () use ($request, $keyType, $description, $lifetimeDays, $readOnly)
			{
				$ids = $this->Selection($request, (int)VICTUAL_USER_ID);
				return ApiKeyService::GetInstance()->CreateApiKey($keyType, $description, $lifetimeDays, null, null, $readOnly, $ids);
			});
		}
		else
		{
			$newApiKey = RolesService::GetInstance()->Mutate($request, User::PERMISSION_ADMIN, function () use ($request, $agent, $keyType, $description, $lifetimeDays, $readOnly)
			{
				$this->RequireHumanAdministrator($request);
				$id = filter_var($agent, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
				$owner = $id === false ? null : UsersService::GetInstance()->FindUser($id);
				if ($keyType !== ApiKeyService::API_KEY_TYPE_DEFAULT || $owner?->kind !== 'agent' || $owner->disabled_at !== null)
				{
					throw new HttpNotFoundException($request);
				}
				return ApiKeyService::GetInstance()->CreateApiKey($keyType, $description, $lifetimeDays, null, $id, $readOnly, $this->Selection($request, $id));
			});
		}
		$newApiKeyId = ApiKeyService::GetInstance()->GetApiKeyId($newApiKey, $keyType);

		// Rendered here rather than redirected to, because this response is the only place
		// the key can ever be shown: what is stored is a SHA-256 hash (plan 11, question
		// 4), so nothing can produce the plaintext again. The obvious alternative - putting
		// it in the redirect URL - is the query-string key path sweep finding S11 exists to
		// remove, in the one place it would be most durable: browser history.
		return $this->RenderApiKeysPage($response, (int)$newApiKeyId, $newApiKey, $description, null, $keyType);
	}

	private function Predecessor(Request $request, array $args)
	{
		$id = filter_var($args['id'] ?? null, FILTER_VALIDATE_INT);
		if ($id === false)
		{
			throw new HttpNotFoundException($request);
		}
		$key = DatabaseService::GetInstance()->ExecuteCredentialStatement(
			'SELECT k.id, k.user_id, k.key_type, k.description, u.disabled_at
			 FROM api_keys k JOIN users u ON u.id = k.user_id WHERE k.id = ? FOR UPDATE OF k', [$id])->fetchObject();
		if (!$key || !in_array($key->key_type, ApiKeyService::USER_ISSUED_KEY_TYPES, true)
			|| ($key->user_id != VICTUAL_USER_ID && !User::HasPermissions(User::PERMISSION_ADMIN)))
		{
			throw new HttpNotFoundException($request);
		}
		return $key;
	}

	/** Changing grants always revokes the predecessor in the same transaction. */
	public function ReplaceApiKey(Request $request, Response $response, array $args)
	{
		[$old, [$plaintext, $id]] = RolesService::GetInstance()->WithGrantLock(function () use ($request, $args)
		{
			$old = $this->Predecessor($request, $args);
			if ($old->disabled_at !== null)
			{
				throw new HttpNotFoundException($request);
			}
			$ids = $this->Selection($request, (int)$old->user_id, true);
			$days = filter_var($request->getParsedBody()['expires_in_days'] ?? null, FILTER_VALIDATE_INT);
			return [$old, ApiKeyService::GetInstance()->ReplaceApiKey((int)$old->id, $ids, $days === false ? null : $days)];
		});
		return $this->RenderApiKeysPage($response, $id, $plaintext, $old->description, $old->id, $old->key_type, true);
	}

	/**
	 * POST /manageapikeys/{id}/rotate - creates a successor for the given regular API
	 * key and renders the manage-keys page showing its plaintext, once (issue #130).
	 *
	 * Rotation discloses a new credential. A non-admin may
	 * only rotate their own key, and any other case (missing id, someone else's key, a
	 * special-purpose key type that has its own rotation story) answers the same 404 a
	 * genuinely missing row would, so ids cannot be enumerated and the special-purpose
	 * types are not offered an action that would regress them.
	 *
	 * This creates the successor only. Retiring the predecessor - so rotation has no
	 * silent side effect - stays the existing, separate "Delete" action on its own row.
	 */
	public function RotateApiKey(Request $request, Response $response, array $args)
	{
		[$old, [$plaintext, $id]] = DatabaseService::GetInstance()->InTransaction(function () use ($request, $args)
		{
			$old = $this->Predecessor($request, $args);
			return [$old, ApiKeyService::GetInstance()->RotateApiKey((int)$old->id)];
		});
		return $this->RenderApiKeysPage($response, $id, $plaintext, $old->description, $old->id, $old->key_type);
	}

	/**
	 * GET /api/openapi/specification - returns victual.openapi.json enriched at runtime
	 * with the installed version, the instance server URL and derived ExposedEntity_*
	 * enum variants (including user entities and minus not editable/deletable/listable
	 * entities) used by the Swagger UI.
	 */
	public function DocumentationSpec(Request $request, Response $response, array $args)
	{
		$spec = $this->GetOpenApispec();

		$applicationService = ApplicationService::GetInstance();
		$versionInfo = $applicationService->GetInstalledVersion();
		$spec->info->version = $versionInfo->Version;
		$spec->info->description = str_replace('PlaceHolderManageApiKeysUrl', $this->AppContainer->get('UrlManager')->ConstructUrl('/manageapikeys'), $spec->info->description);
		$spec->servers[0]->url = $this->AppContainer->get('UrlManager')->ConstructUrl('/api');

		$spec->components->schemas->ExposedEntity_IncludingUserEntities = clone $spec->components->schemas->StringEnumTemplate;
		$spec->components->schemas->ExposedEntity_IncludingUserEntities->enum = []; // the template's own "" member is a placeholder, not an entity
		;
		foreach (UserfieldsService::GetInstance()->GetEntities() as $userEntity)
		{
			array_push($spec->components->schemas->ExposedEntity_IncludingUserEntities->enum, $userEntity);
		}
		sort($spec->components->schemas->ExposedEntity_IncludingUserEntities->enum);

		$spec->components->schemas->ExposedEntity_NotIncludingNotEditable = clone $spec->components->schemas->StringEnumTemplate;
		$spec->components->schemas->ExposedEntity_NotIncludingNotEditable->enum = []; // the template's own "" member is a placeholder, not an entity
		foreach ($spec->components->schemas->ExposedEntity->enum as $value)
		{
			if (!in_array($value, $spec->components->schemas->ExposedEntityNoEdit->enum))
			{
				array_push($spec->components->schemas->ExposedEntity_NotIncludingNotEditable->enum, $value);
			}
		}
		sort($spec->components->schemas->ExposedEntity_NotIncludingNotEditable->enum);

		$spec->components->schemas->ExposedEntity_IncludingUserEntities_NotIncludingNotEditable = clone $spec->components->schemas->StringEnumTemplate;
		$spec->components->schemas->ExposedEntity_IncludingUserEntities_NotIncludingNotEditable->enum = []; // the template's own "" member is a placeholder, not an entity
		foreach ($spec->components->schemas->ExposedEntity_IncludingUserEntities->enum as $value)
		{
			if (!in_array($value, $spec->components->schemas->ExposedEntityNoEdit->enum))
			{
				array_push($spec->components->schemas->ExposedEntity_IncludingUserEntities_NotIncludingNotEditable->enum, $value);
			}
		}
		array_push($spec->components->schemas->ExposedEntity_IncludingUserEntities_NotIncludingNotEditable->enum, 'stock'); // TODO: Don't hardcode this here - stock entries are normally not editable, but the corresponding Userfields are
		sort($spec->components->schemas->ExposedEntity_IncludingUserEntities_NotIncludingNotEditable->enum);

		$spec->components->schemas->ExposedEntity_NotIncludingNotDeletable = clone $spec->components->schemas->StringEnumTemplate;
		$spec->components->schemas->ExposedEntity_NotIncludingNotDeletable->enum = []; // the template's own "" member is a placeholder, not an entity
		foreach ($spec->components->schemas->ExposedEntity->enum as $value)
		{
			if (!in_array($value, $spec->components->schemas->ExposedEntityNoDelete->enum))
			{
				array_push($spec->components->schemas->ExposedEntity_NotIncludingNotDeletable->enum, $value);
			}
		}
		sort($spec->components->schemas->ExposedEntity_NotIncludingNotDeletable->enum);

		$spec->components->schemas->ExposedEntity_NotIncludingNotListable = clone $spec->components->schemas->StringEnumTemplate;
		$spec->components->schemas->ExposedEntity_NotIncludingNotListable->enum = []; // the template's own "" member is a placeholder, not an entity
		foreach ($spec->components->schemas->ExposedEntity->enum as $value)
		{
			if (!in_array($value, $spec->components->schemas->ExposedEntityNoListing->enum))
			{
				array_push($spec->components->schemas->ExposedEntity_NotIncludingNotListable->enum, $value);
			}
		}
		sort($spec->components->schemas->ExposedEntity_NotIncludingNotListable->enum);

		return $this->ApiResponse($response, $spec);
	}

	/**
	 * GET /api - renders the interactive API documentation UI (openapiui view).
	 */
	public function DocumentationUi(Request $request, Response $response, array $args)
	{
		return $this->Render($response, 'openapiui');
	}
}
