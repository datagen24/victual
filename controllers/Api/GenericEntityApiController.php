<?php

namespace Victual\Controllers\Api;

use Victual\Controllers\Users\User;
use Victual\Controllers\Users\UserfileOwnerPolicy;
use Victual\Controllers\Users\EntityReadPolicy;
use Victual\Controllers\Users\EntityWritePolicy;
use Victual\Services\ApiKeyService;
use Victual\Services\Database\DomainRefusal;
use Victual\Services\Database\DomainResult;
use Victual\Services\Database\NativeOperationBackstop;
use Victual\Services\DatabaseService;
use Victual\Services\FieldPolicy;
use Victual\Services\WireBooleans;
use Victual\Services\StockService;
use Victual\Services\UserfieldsService;
use Victual\Services\UsersService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Serves the generic CRUD endpoints /api/objects/{entity}[/{objectId}] and the
 * Userfields endpoints /api/userfields/{entity}/{objectId} for all entities
 * exposed through the OpenAPI spec (ExposedEntity* enums also control which
 * entities can be listed, edited or deleted).
 */
class GenericEntityApiController extends BaseApiController
{
	/** Keep the legacy 403/400 distinction for unknown or read-only entities (issue 1111, inventory 5.5). */
	private static function CheckWrite(Request $request, string $entity, string $method): bool
	{
		$permission = EntityWritePolicy::PERMISSIONS[$entity][$method] ?? null;
		if ($permission === null)
		{
			User::CheckPermission($request, User::PERMISSION_MASTER_DATA_EDIT);
			return false;
		}

		User::CheckPermission($request, $permission);
		return true;
	}

	/**
	 * POST /api/objects/{entity} - creates a new object from the JSON request body.
	 * Requires the entity's create permission (403 otherwise).
	 * As a side effect, creating a product may add below-min-stock products to the
	 * shopping list (per user setting, and only for a caller holding
	 * stock entry read and both item create and update permissions).
	 * The columns the server owns (id, row_created_timestamp) are dropped from the body
	 * before it is written - see WithoutServerOwnedColumns().
	 * Returns { "created_object_id": int } (200) or a 400 error response
	 * (unknown/not exposed/not editable entity, invalid body, or a body that sets no
	 * column at all and would therefore create nothing).
	 */
	public function AddObject(Request $request, Response $response, array $args)
	{
		if (self::CheckWrite($request, $args['entity'], 'POST')
			&& $this->IsValidExposedEntity($args['entity']) && !$this->IsEntityWithNoEdit($args['entity']))
		{
			$requestBody = $this->GetParsedAndFilteredRequestBody($request, $args['entity']);

			return $this->HandleApiCall($response, function () use ($args, $requestBody, $response, $request)
			{
				if ($requestBody === null)
				{
					throw new \Exception('Request body could not be parsed (probably invalid JSON format or missing/wrong Content-Type header)');
				}

				$requestBody = self::WithoutServerOwnedColumns($requestBody);
				$requestBody = $this->WithInstantsRead($request, $args['entity'], $requestBody);

				if ($args['entity'] === 'products')
				{
					// A new product is never already tare-enabled, so any truthy value here
					// is an enable. See RefuseTareEnable().
					$this->RefuseTareEnable($requestBody, false);

					// Maintainer decision D4 (issue #553): a new product's stock unit
					// defaults to its parent's own stock unit when a parent is given and the
					// caller did not supply one of its own - mirroring productform.js's own
					// default, which likewise only ever preselects the picker and never
					// overrides a value already chosen. This method only ever creates (edits
					// go through EditObject() below), so there is no existing product whose
					// own choice this could clobber, and the default is not enforced
					// afterwards - qu_id_stock remains freely editable both here and there.
					if (!empty($requestBody['parent_product_id']) && empty($requestBody['qu_id_stock']))
					{
						$parentProduct = $this->DB->products($requestBody['parent_product_id']);
						if ($parentProduct !== null)
						{
							$requestBody['qu_id_stock'] = $parentProduct->qu_id_stock;
						}
					}
				}

				if (empty($requestBody))
				{
					// LessQL skips the insert for a row with no modified columns, so the
					// endpoint used to ask the driver for the id of an insert that never
					// happened and answer 200 with whatever it said - "0" on SQLite, null
					// on PostgreSQL, an object id on neither. See issue #47.
					throw new EInvalidApiQuery('The request body sets no column of this entity, so there is nothing to create');
				}

				// The insert and its post-save side effect (AddMissingProductsToShoppingList()
				// below) commit or roll back together - audit finding H5 / issue #494. Before
				// this transaction existed, a misconfigured shopping-list id made that call
				// throw after the row was already saved, so the response answered 400 while
				// the insert stayed committed. The transaction is opened *inside* this
				// HandleApiCall() closure rather than around it, deliberately:
				// InRequestTransaction() rolls back on a throw and rethrows - true here
				// because AddObject() is always this request's outermost transaction (nothing
				// above it holds one open); a nested InTransaction() call instead just joins
				// the one already open and leaves rollback to whichever caller opened it, per
				// InTransaction()'s own docblock - so the failure still reaches
				// HandleApiCall()'s own catch and is still answered exactly as before.
				// Wrapping the other way - a transaction around the whole HandleApiCall()
				// call - would see only the 400 Response it returns, a normal return rather
				// than a throw, and would commit it; that is precisely the failure mode audit
				// correction 8 describes ("an outer transaction that sees a normal return can
				// still commit").
				$conversion = null;
				$create = function () use ($args, $requestBody, &$conversion)
				{
					if ($args['entity'] === 'locations')
					{
						// Derived inside the transaction, locked FOR SHARE - see
						// ReadStorageClassTreatsAsFreezerForShare()'s docblock for why a read
						// taken before the transaction opens would not protect against a
						// concurrent edit to the same class.
						$requestBody = $this->WithDerivedIsFreezer($requestBody);
					}

					if (self::IsStorageClassTemperatureWrite($args['entity'], $requestBody))
					{
						return $this->WriteStorageClassTemperatures($requestBody);
					}

					if ($args['entity'] === 'products' && self::IsProductNumberCreate($requestBody))
					{
						$newObjectId = $this->CreateProductWithNumbers($requestBody);
					}
					else
					{
						$newRow = $this->DB->{$args['entity']}()->createRow($requestBody);
						if ($args['entity'] === 'quantity_unit_conversions'
							&& array_filter($requestBody, static fn ($value) => is_array($value) && $value !== []) === [])
						{
							// LessQL omits empty lists and resolves an empty product relation to product_id NULL.
							$newRow->updateReferences();
							$fields = $newRow->getData();
							if (isset($fields['from_qu_id'], $fields['to_qu_id'], $fields['factor'])
								&& array_diff(array_keys($fields), self::CONVERSION_WRITE_COLUMNS) === [])
							{
								$conversion = DomainResult::ForConversionCreate(DatabaseService::GetInstance()->GetDbConnectionRaw());
								return $this->CreateQuantityUnitConversion($fields, $conversion);
							}
						}
						$newRow->save();
						// A product trigger advances another sequence, so lastval() can name the wrong row.
						$newObjectId = $newRow->id;
					}

					if ($args['entity'] === 'products')
					{
						$this->AutoAddMissingProducts();
					}

					// LessQL returns the sequence value as a string. The API returns an integer.
					return $newObjectId === null ? null : (int)$newObjectId;
				};

				try
				{
					$newObjectId = $this->InRequestTransaction($request, $create);
				}
				catch (\PDOException $ex)
				{
					// A deferred trigger can fail at commit. Use the registry held before the write.
					$backstop = $conversion?->ForException($ex);
					if ($backstop === null)
					{
						throw $ex;
					}
					return $this->GenericErrorResponse($response, $backstop['message'], $backstop['status']);
				}

				return $this->ApiResponse($response, ['created_object_id' => $newObjectId]);
			});
		}
		else
		{
			return $this->GenericErrorResponse($response, 'Entity does not exist or is not exposed');
		}
	}

	/** The stock service can both insert items and increase quantities on existing ones. */
	private function AutoAddMissingProducts(): void
	{
		if (StockService::GetInstance()->MayAutoAddMissingProducts())
		{
			StockService::GetInstance()->AddMissingProductsToShoppingList(UsersService::GetInstance()->GetUserSetting(VICTUAL_USER_ID, 'shopping_list_auto_add_below_min_stock_amount_list_id'));
		}
	}

	/**
	 * DELETE /api/objects/{entity}/{objectId} - deletes the given object.
	 * Requires an entity-dependent permission (as in AddObject), answered with 403
	 * when missing; owners can revoke their own keys. Other keys require API_KEYS_DELETE
	 * and the right to administer their owner.
	 * Returns 204 on success, 404 when the object does not exist, or a 400 error
	 * response for an invalid/undeletable entity or a location that still has child
	 * locations.
	 */
	public function DeleteObject(Request $request, Response $response, array $args)
	{
		if (($args['entity'] === 'api_keys' || self::CheckWrite($request, $args['entity'], 'DELETE'))
			&& $this->IsValidExposedEntity($args['entity']) && !$this->IsEntityWithNoDelete($args['entity']))
		{
			$row = $this->DB->{$args['entity']}($args['objectId']);
			if ($row == null || ($args['entity'] === 'api_keys' && !in_array($row->key_type, ApiKeyService::USER_MANAGED_KEY_TYPES, true)))
			{
				return $this->GenericErrorResponse($response, 'Object not found', 404);
			}

			// For another owner, check both the deletion grant and the target. Otherwise
			// anybody could delete anybody's keys, as the ids are sequential.
			// Keys of other users are answered with the same "not found" response as
			// non-existing ones, so that this can't be used to enumerate valid ids.
			if ($args['entity'] == 'api_keys' && $row->user_id != VICTUAL_USER_ID)
			{
				if (!User::HasPermissions(User::PERMISSION_API_KEYS_DELETE) || !User::MayAdminister((int)$row->user_id))
				{
					return $this->GenericErrorResponse($response, 'Object not found', 404);
				}
			}

			// A location that has children is refused, per plan 08 question 2: reparenting
			// silently rewrites where things were and cascading deletes the location stock
			// rows point at. The database refuses it too - migrations/0273.pgsql.sql's
			// `guard_location_children` covers every other write path - but a trigger's text
			// can never reach a client, because GenericErrorResponse() replaces any message
			// beginning `SQLSTATE[` before rendering it. So the message a person reads has to
			// be raised here, and the two are worded identically on purpose.
			if ($args['entity'] == 'locations' && $this->DB->locations()->where('parent_location_id', $row->id)->fetch() != null)
			{
				return $this->GenericErrorResponse($response, 'Location has child locations', 400);
			}

			// Same reasoning as the location check above, for the same kind of tree: plan 30
			// blocks deleting a group with children rather than reparenting or cascading, and
			// migrations/0278.pgsql.sql's `guard_product_group_children` is the backstop for
			// every write path that does not come through here.
			if ($args['entity'] == 'product_groups' && $this->DB->product_groups()->where('parent_product_group_id', $row->id)->fetch() != null)
			{
				return $this->GenericErrorResponse($response, 'Product group has child groups', 400);
			}

			$database = DatabaseService::GetInstance();
			$mapping = NativeOperationBackstop::ForObjectDelete($database->GetDbConnectionRaw());
			$conversion = $args['entity'] === 'quantity_unit_conversions'
				? DomainResult::ForConversionDelete($database->GetDbConnectionRaw())
				: null;
			try
			{
				if ($args['entity'] === 'locations')
				{
					$this->DeleteLocation($database, $row->id, fn () => User::HasPermissions(User::PERMISSION_USER_ACCOUNTS_READ));
				}
				elseif ($conversion !== null)
				{
					$database->InTransaction(function () use ($database, $conversion, $row) {
						$write = $database->GetDbConnectionRaw()->prepare('SELECT ok, code, context, payload FROM public.delete_quantity_unit_conversion(?)');
						$write->execute([(int)$row->id]);
						$conversion->RequireBooleanPayload($write->fetchAll(\PDO::FETCH_ASSOC), true);
						self::MarkEntityWritten($database);
					});
				}
				elseif (in_array($args['entity'], UserfileOwnerPolicy::CASCADING_OWNER_ENTITIES, true))
				{
					// The row's userfield values are deleted with it, and with them any
					// reference that protected a file (#920)
					UserfileOwnerPolicy::GuardOwnershipChange($request, fn () => $row->delete());
				}
				elseif ($args['entity'] == 'api_keys')
				{
					$database->InTransaction(fn () => $database->RunCredentialWork(fn () => $row->delete()));
				}
				else
				{
					$row->delete();
				}
			}
			catch (DomainRefusal $refusal)
			{
				return $this->GenericErrorResponse($response, $refusal->getMessage(), $refusal->getCode());
			}
			catch (\PDOException $ex)
			{
				$backstop = $conversion?->ForException($ex) ?? $mapping->ForException($ex);
				if ($backstop !== null)
				{
					return $this->GenericErrorResponse($response, $backstop['message'], $backstop['status']);
				}

				throw $ex;
			}

			return $this->EmptyApiResponse($response);
		}
		else
		{
			return $this->GenericErrorResponse($response, 'Invalid entity');
		}
	}

	/**
	 * PUT /api/objects/{entity}/{objectId} - updates the given object with the JSON
	 * request body. Requires the entity's update permission (403 otherwise).
	 * The columns the server owns (id, row_created_timestamp) are dropped from the body
	 * before it is written - see WithoutServerOwnedColumns().
	 * Returns 204 on success, 404 when the object does not exist, or a 400 error
	 * response (invalid/not editable entity or invalid body).
	 */
	public function EditObject(Request $request, Response $response, array $args)
	{
		if (self::CheckWrite($request, $args['entity'], 'PUT')
			&& $this->IsValidExposedEntity($args['entity']) && !$this->IsEntityWithNoEdit($args['entity']))
		{
			$requestBody = $this->GetParsedAndFilteredRequestBody($request, $args['entity']);

			return $this->HandleApiCall($response, function () use ($args, $requestBody, $response, $request)
			{
				if ($requestBody === null)
				{
					throw new \Exception('Request body could not be parsed (probably invalid JSON format or missing/wrong Content-Type header)');
				}

				$row = $this->DB->{$args['entity']}($args['objectId']);
				if ($row == null)
				{
					throw new EObjectNotFound('Object not found');
				}

				$requestBody = self::WithoutServerOwnedColumns($requestBody);
				$requestBody = $this->WithInstantsRead($request, $args['entity'], $requestBody);

				if ($args['entity'] === 'products')
				{
					$this->RefuseTareEnable($requestBody, boolval($row->enable_tare_weight_handling));
					$this->RefuseMeasuredContainerQuIdStockChange($requestBody, $row);
				}

				// Same reasoning as AddObject(): the update and its post-save side effects
				// (AddMissingProductsToShoppingList() below, and the locations sync a storage
				// class edit triggers) commit or roll back together - audit finding H5 / issue
				// #494, and M9 / issue #509 for the class-edit propagation specifically.
				// EditObject() is likewise always this request's outermost transaction.
				$conversion = null;
				$edit = function () use ($args, $request, $requestBody, $row, &$conversion)
				{
					if ($args['entity'] === 'locations')
					{
						// Derived inside the transaction, locked FOR SHARE - see
						// ReadStorageClassTreatsAsFreezerForShare()'s docblock for why a read
						// taken before the transaction opens would not protect against a
						// concurrent edit to the same class.
						$requestBody = $this->WithDerivedIsFreezer($requestBody, $row->storage_class_id);
					}

					if ($args['entity'] === 'userfields')
					{
						UserfileOwnerPolicy::GuardOwnershipChange($request, function () use ($request, $row, $requestBody)
						{
							// Another edit could have moved the definition while we waited for the
							// ownership lock. Authorize the move against the current source.
							$field = UserfieldsService::GetInstance()->GetField($row->id);
							if ($field === null)
							{
								throw new EObjectNotFound('Object not found');
							}
							if (array_key_exists('entity', $requestBody) && $requestBody['entity'] !== $field->entity)
							{
								EntityReadPolicy::CheckFieldMove($request, $field->entity, $requestBody['entity']);
							}
							$field->update($requestBody);
						});
					}
					elseif (self::IsStorageClassTemperatureWrite($args['entity'], $requestBody))
					{
						$changes = $row->setData($requestBody)->getModified();
						if ($changes !== [])
						{
							$this->WriteStorageClassTemperatures($changes, (int)$row->id);
						}
					}
					elseif ($args['entity'] === 'quantity_unit_conversions'
						&& array_filter($requestBody, static fn ($value) => is_array($value) && $value !== []) === [])
					{
						// As on create, LessQL skips empty lists and resolves an empty product to NULL.
						$row->setData($requestBody)->updateReferences();
						$changes = $row->getModified();
						if (array_diff(array_keys($changes), self::CONVERSION_WRITE_COLUMNS) !== [])
						{
							$row->save();
						}
						elseif ($changes !== [])
						{
							$conversion = DomainResult::ForConversionUpdate(DatabaseService::GetInstance()->GetDbConnectionRaw());
							$this->UpdateQuantityUnitConversion((int)$row->id, $changes, $conversion);
						}
					}
					elseif ($args['entity'] === 'products' && array_intersect(array_keys($requestBody), DomainResult::PRODUCT_NUMBER_COLUMNS) !== []
						&& array_filter($requestBody, 'is_array') === [])
					{
						$changes = $row->setData($requestBody)->getModified();
						$columns = array_keys($changes);
						if (array_intersect($columns, DomainResult::PRODUCT_NUMBER_COLUMNS) !== []
							&& array_diff($columns, DomainResult::PRODUCT_NUMBER_COLUMNS, ['name', 'description', 'picture_file_name']) === [])
						{
							$this->UpdateProductNumbers((int)$row->id, $changes);
						}
						else
						{
							$row->save();
						}
					}
					else
					{
						$row->update($requestBody);
					}

					if ($args['entity'] === 'storage_classes' && array_key_exists('treats_as_freezer', $requestBody))
					{
						$this->PropagateFreezerFlagToLocations((int)$row->id);
					}

					if ($args['entity'] === 'products')
					{
						$this->AutoAddMissingProducts();
					}
				};

				try
				{
					$this->InRequestTransaction($request, $edit);
				}
				catch (\PDOException $ex)
				{
					$backstop = $conversion?->ForException($ex);
					if ($backstop === null)
					{
						throw $ex;
					}
					return $this->GenericErrorResponse($response, $backstop['message'], $backstop['status']);
				}

				return $this->EmptyApiResponse($response);
			});
		}
		else
		{
			return $this->GenericErrorResponse($response, 'Entity does not exist or is not exposed');
		}
	}

	/**
	 * GET /api/objects/{entity}/{objectId} - returns a single object including its
	 * Userfield values under the "userfields" key (an empty object when none exist).
	 * Returns 400 for an unknown/not listable entity and 404 when the object does not exist.
	 */
	public function GetObject(Request $request, Response $response, array $args)
	{
		if (!EntityReadPolicy::Covers($args['entity']) || !$this->IsValidExposedEntity($args['entity']) || $this->IsEntityWithNoListing($args['entity']))
		{
			return $this->GenericErrorResponse($response, 'Entity does not exist or is not exposed');
		}
		EntityReadPolicy::Check($request, $args['entity']);
		$this->AssertWholeObjectReadable($request, $args['entity']);

		$object = $args['entity'] === 'label_printer_status'
			? $this->DB->label_printer_status()->where('printer_id', $args['objectId'])->fetch()
			: $this->DB->{$args['entity']}($args['objectId']);
		if ($args['entity'] === 'locations')
		{
			$object = $this->DB->locations()->select('id, name, description, row_created_timestamp, is_freezer, active, parent_location_id, storage_class_id, tare_weight, tare_qu_id')->where('id', $args['objectId'])->fetch();
		}
		if ($object == null)
		{
			return $this->GenericErrorResponse($response, 'Object not found', 404);
		}

		// TODO: Handle this somehow more generically
		$referencingId = $args['objectId'];
		if ($args['entity'] == 'stock')
		{
			$referencingId = $object->stock_id;
		}
		$userfields = UserfieldsService::GetInstance()->GetValues($args['entity'], $referencingId);
		$object['userfields'] = (object)$userfields;

		$object = FieldPolicy::GetInstance()->RedactRow($args['entity'], $object);
		$object = WireBooleans::Coerce($args['entity'], $object);
		if ($args['entity'] === 'storage_classes')
		{
			self::NormalizeStorageClassTemperatures($object);
		}

		return $this->ApiResponse($response, $object);
	}

	/**
	 * GET /api/objects/{entity} - lists all objects of the given entity, filterable via
	 * the generic query/limit/offset/order query parameters; when Userfields exist for
	 * the entity, each object gets a "userfields" key/value map attached.
	 * Returns 400 for an unknown or not listable entity.
	 */
	public function GetObjects(Request $request, Response $response, array $args)
	{
		if (!EntityReadPolicy::Covers($args['entity']) || !$this->IsValidExposedEntity($args['entity']) || $this->IsEntityWithNoListing($args['entity']))
		{
			return $this->GenericErrorResponse($response, 'Entity does not exist or is not exposed');
		}
		EntityReadPolicy::Check($request, $args['entity']);
		$this->AssertWholeObjectReadable($request, $args['entity']);

		$queryParams = $request->getQueryParams();
		$source = $this->DB->{$args['entity']}();
		if ($args['entity'] === 'locations')
		{
			// The generation is exposed only by the additive label context route.
			$source = $source->select('id, name, description, row_created_timestamp, is_freezer, active, parent_location_id, storage_class_id, tare_weight, tare_qu_id');
		}
		$objects = $this->MaterialiseFiltered($request, $this->QueryData($request, $source, $queryParams), $queryParams);

		$userfields = UserfieldsService::GetInstance()->GetFields($args['entity']);
		if (count($userfields) > 0)
		{
			$allUserfieldValues = UserfieldsService::GetInstance()->GetAllValues($args['entity']);

			foreach ($objects as $object)
			{
				$userfieldKeyValuePairs = null;
				foreach ($userfields as $userfield)
				{
					// TODO: Handle this somehow more generically
					$userfieldReference = 'id';
					if ($args['entity'] == 'stock')
					{
						$userfieldReference = 'stock_id';
					}

					$value = FindObjectInArrayByPropertyValue(FindAllObjectsInArrayByPropertyValue($allUserfieldValues, 'object_id', $object->{$userfieldReference}), 'name', $userfield->name);
					if ($value)
					{
						$userfieldKeyValuePairs[$userfield->name] = $value->value;
					}
					else
					{
						$userfieldKeyValuePairs[$userfield->name] = null;
					}
				}

				$object->userfields = $userfieldKeyValuePairs;
			}
		}

		$objects = FieldPolicy::GetInstance()->RedactRows($args['entity'], $objects);
		$objects = WireBooleans::CoerceRows($args['entity'], $objects);
		if ($args['entity'] === 'storage_classes')
		{
			foreach ($objects as $object)
			{
				self::NormalizeStorageClassTemperatures($object);
			}
		}

		return $this->ApiResponse($response, $objects);
	}

	/** PostgreSQL NUMERIC arrives as a string; these two documented fields are numbers. */
	private static function NormalizeStorageClassTemperatures(object $row): void
	{
		foreach (['min_temp_c', 'max_temp_c'] as $column)
		{
			if (isset($row->$column))
			{
				$row->$column = (float)$row->$column;
			}
		}
	}

	/**
	 * GET /api/userfields/{entity}/{objectId} - returns the Userfield values of the
	 * given object as a key/value map (200) or a 400 error response.
	 */
	public function GetUserfields(Request $request, Response $response, array $args)
	{
		// The current-user profile remains readable without household user-directory access.
		if (!EntityReadPolicy::Covers($args['entity']))
		{
			return $this->GenericErrorResponse($response, 'Entity does not exist or is not exposed');
		}
		if ($args['entity'] !== 'users' || (string)$args['objectId'] !== (string)VICTUAL_USER_ID)
		{
			EntityReadPolicy::Check($request, $args['entity']);
		}
		return $this->HandleApiCall($response, function () use ($args, $response)
		{
			return $this->ApiResponse($response, UserfieldsService::GetInstance()->GetValues($args['entity'], $args['objectId']));
		});
	}

	/**
	 * PUT /api/userfields/{entity}/{objectId} - sets the Userfield values of the given
	 * object from the JSON request body (a key/value map).
	 * Requires the USERFIELD_VALUES_UPDATE permission (403 otherwise).
	 * Returns 204 on success or a 400 error response.
	 */
	public function SetUserfields(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_USERFIELD_VALUES_UPDATE);

		$requestBody = $this->GetParsedAndFilteredRequestBody($request);

		return $this->HandleApiCall($response, function () use ($args, $request, $requestBody, $response)
		{
			if ($requestBody === null)
			{
				throw new \Exception('Request body could not be parsed (probably invalid JSON format or missing/wrong Content-Type header)');
			}

			// Clearing or replacing a value that names a file removes that owner's reference,
			// which can widen who may read the file (#920): the write needs read permission on
			// every owner of each file whose references it changes
			UserfileOwnerPolicy::GuardOwnershipChange($request, fn () => UserfieldsService::GetInstance()->SetValues($args['entity'], $args['objectId'], $requestBody));
			return $this->EmptyApiResponse($response);
		});
	}

	/**
	 * The request body with the columns the server owns removed.
	 *
	 * AddObject() and EditObject() hand the parsed body straight to LessQL's createRow()
	 * and update(), which write whatever keys it contains - so any account that may edit
	 * master data could rewrite a row's primary key and its creation timestamp on every
	 * exposed entity (sweep finding S16). Rewriting an id relocates a row out from under
	 * every foreign key that names it; rewriting row_created_timestamp rewrites history.
	 *
	 * A blocklist of two rather than a per-entity allowlist derived from the spec's entity
	 * schemas, deliberately and for now: the allowlist is only correct if those schemas are
	 * complete, which has never been tested. Plan 11 question 5 parks it behind
	 * plan 14 piece 2, which is what will make them trustworthy.
	 *
	 * The keys are dropped rather than refused, so a client that reads an object, edits one
	 * field and PUTs the whole thing back - which is what the fork's own forms do - keeps
	 * working.
	 *
	 * @param array $requestBody The parsed and purified request body
	 * @return array
	 */
	private static function WithoutServerOwnedColumns(array $requestBody): array
	{
		foreach (self::SERVER_OWNED_COLUMNS as $column)
		{
			unset($requestBody[$column]);
		}

		// "userfields" is not a column of any entity table - UserfieldsService keeps them in
		// their own table, keyed by entity name and object id (see GetObject()'s and
		// GetObjects()'s own docblocks for the key this drops). A body that still carries it
		// - what a client sends back after reading an object, since GetObject()/GetObjects()
		// attach it to every response - made LessQL answer "SQLSTATE[42703]: undefined
		// column" when writing back, which HandleApiCall() turns into a 400: exactly the
		// read-edit-write round trip this function's own docblock says a client gets to rely
		// on. A body that means to change Userfield values uses SetUserfields()
		// (PUT /api/userfields/{entity}/{objectId}), the only path that writes them. Audit
		// finding H10 / issue #499.
		unset($requestBody['userfields']);

		return $requestBody;
	}

	/**
	 * Columns of an exposed entity that no client may write through the generic CRUD
	 * endpoints, whatever permission it holds. See WithoutServerOwnedColumns().
	 */
	private const SERVER_OWNED_COLUMNS = ['id', 'row_created_timestamp', 'import_epoch'];

	private const STORAGE_CLASS_WRITE_COLUMNS = ['min_temp_c', 'max_temp_c', 'name', 'sort_order', 'active', 'treats_as_freezer'];

	private static function IsStorageClassTemperatureWrite(string $entity, array $body): bool
	{
		// Nested LessQL rows and unknown columns keep their original save path.
		return $entity === 'storage_classes'
			&& (array_key_exists('min_temp_c', $body) || array_key_exists('max_temp_c', $body))
			&& array_diff(array_keys($body), self::STORAGE_CLASS_WRITE_COLUMNS) === []
			&& array_filter($body, 'is_array') === [];
	}

	private function WriteStorageClassTemperatures(array $fields, ?int $id = null): int
	{
		$database = DatabaseService::GetInstance();
		$pdo = $database->GetDbConnectionRaw();
		$mapping = DomainResult::ForFiniteNumber($pdo);

		$values = [$id];
		$supplied = [];
		foreach (self::STORAGE_CLASS_WRITE_COLUMNS as $column)
		{
			$value = $fields[$column] ?? null;
			// LessQL quotes booleans as 0/1 and formats floats before binding.
			$values[] = is_bool($value) ? (int)$value : $this->DB->format($value);
			$supplied[] = array_key_exists($column, $fields) ? 'true' : 'false';
		}
		$write = $pdo->prepare('SELECT ok, code, context, payload FROM public.write_storage_class_temperatures(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
		$write->execute(array_merge($values, $supplied));
		$rows = $write->fetchAll(\PDO::FETCH_ASSOC);
		if ($id === null)
		{
			$id = $mapping->RequireEntityId($rows);
		}
		else
		{
			$mapping->RequireBooleanPayload($rows, true);
		}

		// The function writes through PDO, bypassing LessQL's change tracking.
		if (!$database->IsBookkeeping())
		{
			$database->MarkDbChanged();
			$database->MarkDataChanged();
		}
		return $id;
	}

	private static function IsProductNumberCreate(array $fields): bool
	{
		return array_intersect(array_keys($fields), DomainResult::PRODUCT_NUMBER_COLUMNS) !== []
			&& array_filter($fields, 'is_array') === []
			&& array_diff(array_keys($fields), DomainResult::PRODUCT_NUMBER_COLUMNS, [
				'name', 'description', 'product_group_id', 'active', 'location_id', 'shopping_location_id',
				'qu_id_purchase', 'qu_id_stock', 'default_best_before_days', 'default_best_before_days_after_open',
				'default_best_before_days_after_freezing', 'default_best_before_days_after_thawing', 'picture_file_name',
				'enable_tare_weight_handling', 'not_check_stock_fulfillment_for_recipes', 'parent_product_id',
				'cumulate_min_stock_amount_of_sub_products', 'due_type', 'hide_on_stock_overview', 'default_stock_label_type',
				'should_not_be_frozen', 'treat_opened_as_out_of_stock', 'no_own_stock', 'default_consume_location_id',
				'move_on_open', 'qu_id_consume', 'auto_reprint_stock_label', 'qu_id_price', 'disable_open',
				'default_purchase_price_type', 'default_refill_location_id_from', 'default_refill_location_id_to',
				'default_shopping_list_id'
			]) === [];
	}

	private function ScalarFieldsJson(array $fields): string
	{
		foreach ($fields as $column => $value)
		{
			// LessQL quotes booleans as 0/1 and formats floats before quoting them.
			$fields[$column] = is_bool($value) ? (int)$value : $this->DB->format($value);
		}
		return json_encode($fields, JSON_THROW_ON_ERROR);
	}

	private function CreateProductWithNumbers(array $fields): int
	{
		$database = DatabaseService::GetInstance();
		$pdo = $database->GetDbConnectionRaw();
		$mapping = DomainResult::ForProductNumbers($pdo);
		$write = $pdo->prepare('SELECT ok, code, context, payload FROM public.create_product_with_numbers(?::jsonb)');
		$write->execute([$this->ScalarFieldsJson($fields)]);
		$id = $mapping->RequireEntityId($write->fetchAll(\PDO::FETCH_ASSOC));
		self::MarkEntityWritten($database);
		return $id;
	}

	private function UpdateProductNumbers(int $id, array $changes): void
	{
		$database = DatabaseService::GetInstance();
		$pdo = $database->GetDbConnectionRaw();
		$mapping = DomainResult::ForProductNumbers($pdo);
		$write = $pdo->prepare('SELECT ok, code, context, payload FROM public.update_product_numbers(?, ?::jsonb)');
		$write->execute([$id, $this->ScalarFieldsJson($changes)]);
		$mapping->RequireBooleanPayload($write->fetchAll(\PDO::FETCH_ASSOC), true);
		self::MarkEntityWritten($database);
	}

	private const CONVERSION_WRITE_COLUMNS = ['from_qu_id', 'to_qu_id', 'factor', 'product_id'];

	private function CreateQuantityUnitConversion(array $fields, DomainResult $mapping): int
	{
		$values = [];
		foreach (self::CONVERSION_WRITE_COLUMNS as $column)
		{
			$value = $fields[$column] ?? null;
			$values[] = is_bool($value) ? (int)$value : $this->DB->format($value);
		}

		$database = DatabaseService::GetInstance();
		$pdo = $database->GetDbConnectionRaw();
		$write = $pdo->prepare('SELECT ok, code, context, payload FROM public.create_quantity_unit_conversion(?, ?, ?, ?)');
		$write->execute($values);
		$id = $mapping->RequireEntityId($write->fetchAll(\PDO::FETCH_ASSOC));
		self::MarkEntityWritten($database);
		return $id;
	}

	private function UpdateQuantityUnitConversion(int $id, array $changes, DomainResult $mapping): void
	{
		$database = DatabaseService::GetInstance();
		$pdo = $database->GetDbConnectionRaw();
		if (array_keys($changes) === ['factor'])
		{
			$factor = $changes['factor'];
			$write = $pdo->prepare('SELECT ok, code, context, payload FROM public.update_conversion_factor(?, ?)');
			$write->execute([$id, is_bool($factor) ? (int)$factor : $this->DB->format($factor)]);
		}
		else
		{
			$write = $pdo->prepare(array_key_exists('factor', $changes)
				? 'SELECT ok, code, context, payload FROM public.update_conversion_fields(?, ?::jsonb)'
				: 'SELECT ok, code, context, payload FROM public.move_quantity_unit_conversion(?, ?::jsonb)');
			$write->execute([$id, $this->ScalarFieldsJson($changes)]);
		}
		$mapping->RequireBooleanPayload($write->fetchAll(\PDO::FETCH_ASSOC), true);
		self::MarkEntityWritten($database);
	}

	private static function MarkEntityWritten(DatabaseService $database): void
	{
		if (!$database->IsBookkeeping())
		{
			$database->MarkDbChanged();
			$database->MarkDataChanged();
		}
	}

	/** The same refusal for a caller who may not list users: the count only. */
	private const MAPPING_LOCATION_REFUSAL_MESSAGE_ANONYMOUS = 'Location is the fixed location of %d consumption mapping(s); ask their owners to change or delete them before deleting the location';

	/** DeleteObject()'s answer to a location that a consumption mapping names (migration 0306); %d is the mapping count and %s the owners' usernames. */
	private const MAPPING_LOCATION_REFUSAL_MESSAGE = 'Location is the fixed location of %d consumption mapping(s), owned by: %s; ask the owner to change or delete them before deleting the location';

	private function DeleteLocation(DatabaseService $database, int $locationId, callable $mayListOwners): void
	{
		$pdo = $database->GetDbConnectionRaw();
		$mapping = DomainResult::ForLocationDelete($pdo);

		$database->InTransaction(function () use ($pdo, $mapping, $locationId, $mayListOwners)
		{
			// Keep the mapping count and its owners from one read. The stock refusal takes precedence.
			$owners = $pdo->prepare('SELECT user_id FROM consumption_mappings WHERE location_id = ?');
			$owners->execute([$locationId]);
			$userIds = $owners->fetchAll(\PDO::FETCH_COLUMN);
			$checkOnly = $userIds !== [];

			$statement = $pdo->prepare('SELECT ok, code, context, payload FROM public.delete_location(?, ?)');
			$statement->bindValue(1, $locationId, \PDO::PARAM_INT);
			$statement->bindValue(2, $checkOnly, \PDO::PARAM_BOOL);
			$statement->execute();
			$mapping->RequireBooleanPayload($statement->fetchAll(\PDO::FETCH_ASSOC), !$checkOnly);

			if ($checkOnly)
			{
				if (!$mayListOwners())
				{
					throw new DomainRefusal(sprintf(self::MAPPING_LOCATION_REFUSAL_MESSAGE_ANONYMOUS, count($userIds)), 400);
				}

				$usernames = [];
				foreach ($this->DB->users()->where('id', array_values(array_unique($userIds))) as $owner)
				{
					$usernames[] = $owner->username;
				}
				sort($usernames);
				throw new DomainRefusal(sprintf(self::MAPPING_LOCATION_REFUSAL_MESSAGE, count($userIds), implode(', ', $usernames)), 400);
			}
		});

		// SELECT invoking a write function bypasses the LessQL write callback.
		if (!$database->IsBookkeeping())
		{
			$database->MarkDbChanged();
			$database->MarkDataChanged();
		}
	}

	/**
	 * Plan 23 questions 1 and 2: is_freezer is derived from the chosen storage class, and
	 * the derivation lives here rather than in a trigger, because the importer - the only
	 * other writer of this table - never sets a class at all (bin/victual-db-import reads
	 * upstream grocy SQLite, which has no storage_classes concept), so a trigger would fire
	 * on no rows.
	 *
	 * A request body that sets storage_class_id (to anything but null) has is_freezer
	 * overwritten from that class's treats_as_freezer, regardless of what the same request
	 * otherwise submits for is_freezer - the class becomes the sole writer from that point
	 * on, which is what keeps the two from silently disagreeing about the same physical
	 * fact.
	 *
	 * A body that leaves storage_class_id absent consults $persistedStorageClassId instead -
	 * the class already on the row, for EditObject() - and derives from that one the same
	 * way. Audit finding M9 / issue #509: a location that already carried a freezer class
	 * accepted PUT {"is_freezer":0} with no storage_class_id in the body, because this
	 * method previously only derived when the request itself named a class, treating an
	 * absent key the same as a location with no class at all. AddObject() has no persisted
	 * row to consult and always passes null here, so this parameter only ever applies to
	 * EditObject() - a location keeps whatever is_freezer it is given at creation unless the
	 * same request also names a class.
	 *
	 * A body that sets storage_class_id to null, or one that names no class at all (neither
	 * in the request nor already on the row), leaves is_freezer exactly as submitted: an
	 * unclassified location keeps that flag independently editable, per question 3's answer
	 * that a location may have no class.
	 *
	 * An unresolvable storage_class_id (deleted between the picker loading and the request
	 * landing, or simply invalid) is left alone here and falls through to the write itself,
	 * which the FOREIGN KEY on locations.storage_class_id refuses.
	 *
	 * Callers must run this inside their own transaction: it takes FOR SHARE on the class row
	 * (see ReadStorageClassTreatsAsFreezerForShare()) and that lock only holds for as long as
	 * a transaction is open around it.
	 *
	 * @param array $requestBody The parsed, purified, server-owned-column-stripped request body
	 * @param int|string|null $persistedStorageClassId The row's current storage_class_id
	 *   before this request (EditObject()), or null (AddObject(), or when it is unclassified)
	 */
	private function WithDerivedIsFreezer(array $requestBody, $persistedStorageClassId = null): array
	{
		if (array_key_exists('storage_class_id', $requestBody))
		{
			if ($requestBody['storage_class_id'] === null)
			{
				return $requestBody;
			}

			$classId = $requestBody['storage_class_id'];
		}
		elseif ($persistedStorageClassId !== null)
		{
			$classId = $persistedStorageClassId;
		}
		else
		{
			return $requestBody;
		}

		$treatsAsFreezer = $this->ReadStorageClassTreatsAsFreezerForShare((int)$classId);
		if ($treatsAsFreezer !== null)
		{
			$requestBody['is_freezer'] = $treatsAsFreezer;
		}

		return $requestBody;
	}

	/**
	 * storage_classes.treats_as_freezer for $classId, or null when the id does not resolve -
	 * left for the write itself to refuse via the FOREIGN KEY, per WithDerivedIsFreezer()'s
	 * own docblock.
	 *
	 * FOR SHARE, and a raw statement rather than $this->DB->storage_classes($id): this must be
	 * called from inside the caller's InRequestTransaction() closure for the lock to be real -
	 * one taken before a transaction opens, or with none open at all, releases the instant the
	 * statement finishes and protects nothing, the same point
	 * DatabaseService::LockProductStock()'s own docblock makes. Held until the caller's
	 * transaction commits or rolls back, it blocks a concurrent edit to the same class -
	 * whether another WithDerivedIsFreezer() caller or PropagateFreezerFlagToLocations() -
	 * from changing treats_as_freezer between this read and the write this request makes with
	 * it, which is what would otherwise let a location and its class disagree the moment the
	 * other transaction commits.
	 *
	 * @return int|null
	 */
	private function ReadStorageClassTreatsAsFreezerForShare(int $classId): ?int
	{
		$statement = DatabaseService::GetInstance()->GetDbConnectionRaw()
			->prepare('SELECT treats_as_freezer FROM storage_classes WHERE id = ? FOR SHARE');
		$statement->execute([$classId]);
		$value = $statement->fetchColumn();

		return $value === false ? null : (int)$value;
	}

	/**
	 * Rewrites is_freezer on every location currently carrying $storageClassId, from the
	 * class's own just-updated row rather than from the request body's value for it. Audit
	 * finding M9 / issue #509, and a defect in this method's own first version found by
	 * review: (int)(bool) on the request's treats_as_freezer disagreed with what PostgreSQL
	 * actually stored for a value the two parse differently - "00", " 0" and "+0" are all 0 to
	 * PostgreSQL's SMALLINT cast, the same cast $row->update() applies two lines above when it
	 * writes this same column, but PHP's (bool) treats every one of those strings as true. So
	 * (int)(bool)$treatsAsFreezer produced 1 immediately after the class itself had been
	 * stored as 0 - the exact contradiction this method exists to prevent, now produced by an
	 * *accepted* edit rather than by a stale one. Reading treats_as_freezer back from
	 * storage_classes inside this one UPDATE removes PHP's interpretation of the request from
	 * this path entirely: the value every location receives is, by construction, the value the
	 * class row holds, whatever type the request sent it as.
	 *
	 * Called from EditObject()'s InRequestTransaction() closure, after $row->update(), so this
	 * UPDATE commits or rolls back with the class edit that triggered it.
	 *
	 * No migration and no trigger: an application write path is question 2's own answer for
	 * WithDerivedIsFreezer(), for the same reason it applies here - nothing about editing a
	 * class needs a trigger to see it, since every location referencing the class is already
	 * reachable from this one UPDATE.
	 *
	 * @param int $storageClassId
	 */
	private function PropagateFreezerFlagToLocations(int $storageClassId): void
	{
		$statement = DatabaseService::GetInstance()->GetDbConnectionRaw()->prepare(
			'UPDATE locations SET is_freezer = (SELECT treats_as_freezer FROM storage_classes WHERE id = ?) WHERE storage_class_id = ?'
		);
		$statement->execute([$storageClassId, $storageClassId]);
	}

	/**
	 * ADR-0022 decisions 4 and 7 (2026-09-14), question 1's decided answer: the product-level
	 * tare mechanism is retired, `enable_tare_weight_handling` and `tare_weight` stay on the
	 * wire at their current values, and *enabling* the flag from here on answers 400 naming
	 * the per-entry (docs/plans/landed/28-open-container-measurement.md) or per-location
	 * (docs/plans/landed/29-working-container-replenishment.md) tare that replaced it.
	 *
	 * Only the 0 -> 1 transition is refused. A product that already has the flag enabled can
	 * still be saved unchanged - this is a business rule about what a client may newly
	 * choose, not a constraint on data that predates the retirement, and `products` carries
	 * no CHECK of its own for the same reason plan 28's spike gives for convertibility
	 * (.devtools/adr0022/RESULTS.md#prerequisite-7-conversion-failure): the fact being refused is
	 * not a property of the row being written, it is a property of the write itself.
	 *
	 * @param array $requestBody The parsed, purified, server-owned-column-stripped request body
	 * @param bool $currentlyEnabled Whether the row already has the flag enabled (false for AddObject)
	 * @throws EInvalidApiQuery When the body sets the flag to a truthy value it was not already at
	 */
	private function RefuseTareEnable(array $requestBody, bool $currentlyEnabled): void
	{
		if (!array_key_exists('enable_tare_weight_handling', $requestBody))
		{
			return;
		}

		if (boolval($requestBody['enable_tare_weight_handling']) && !$currentlyEnabled)
		{
			throw new EInvalidApiQuery('enable_tare_weight_handling can no longer be enabled - weigh an opened purchased container on the stock entry instead (docs/plans/landed/28-open-container-measurement.md), or a refillable vessel on its location (docs/plans/landed/29-working-container-replenishment.md)');
		}
	}

	/**
	 * Issue #546 (#487 remediation). trg_cascade_change_qu_id_stock
	 * (db/pgsql/baseline/06_triggers_a.sql, migrations/0294.pgsql.sql) already refuses, at
	 * the database itself, a qu_id_stock change that would rescale a live measured open
	 * container's amount away from 1 (stock_measurement_coherence_check,
	 * migrations/0275.pgsql.sql) - but a trigger's RAISE EXCEPTION reaches the wire as raw
	 * SQLSTATE text, which BaseApiController::WithoutDriverText() (issue #498/#487 H9)
	 * replaces with its generic "database rejected this request" message before it reaches
	 * the caller. This mirrors that trigger's own guard - the same factor, resolved the
	 * same way, checking the same `stock` rows - purely so this write path answers a clear,
	 * actionable 400 instead of relying on the generic sanitiser. The trigger itself stays
	 * the authoritative backstop for every other write path (imports, direct SQL, future
	 * callers), and deliberately does not also check `stock_log` for a live, undoable
	 * measured consume booking with no live `stock` row - see migrations/0294.pgsql.sql's
	 * header comment for why that would lock the product's stock unit forever.
	 *
	 * @param array $requestBody The parsed, purified, server-owned-column-stripped request body
	 * @param object $row The product row as it currently stands (before this edit)
	 * @throws EInvalidApiQuery When the change would rescale a live measured open container
	 */
	private function RefuseMeasuredContainerQuIdStockChange(array $requestBody, $row): void
	{
		if (!array_key_exists('qu_id_stock', $requestBody))
		{
			return;
		}

		$newQuId = (int)$requestBody['qu_id_stock'];
		$oldQuId = (int)$row->qu_id_stock;

		if ($newQuId === $oldQuId)
		{
			return;
		}

		$factor = \Victual\Services\Database\ProductQuFactor::ReadRaw($row->id, $oldQuId, $newQuId);
		$factor = $factor === false ? 1.0 : (float)$factor;

		if ($factor == 1.0)
		{
			return;
		}

		if ($this->DB->stock()->where('product_id = :1 AND opened_amount IS NOT NULL', $row->id)->fetch() !== null)
		{
			throw new EInvalidApiQuery('qu_id_stock cannot be changed: this product has a measured open container - consume or weigh it first');
		}
	}

	/**
	 * Whether the given entity is excluded from listing/reading (per OpenAPI spec enum).
	 */
	private function IsEntityWithNoListing($entity)
	{
		return in_array($entity, $this->GetOpenApispec()->components->schemas->ExposedEntityNoListing->enum);
	}

	/**
	 * Whether the given entity cannot be created/edited through this API (per OpenAPI spec enum).
	 */
	private function IsEntityWithNoEdit($entity)
	{
		return in_array($entity, $this->GetOpenApispec()->components->schemas->ExposedEntityNoEdit->enum);
	}

	/**
	 * Whether the given entity cannot be deleted through this API (per OpenAPI spec enum).
	 */
	private function IsEntityWithNoDelete($entity)
	{
		return in_array($entity, $this->GetOpenApispec()->components->schemas->ExposedEntityNoDelete->enum);
	}

	/**
	 * Whether the given entity is exposed through this API at all (per OpenAPI spec enum).
	 */
	private function IsValidExposedEntity($entity)
	{
		return in_array($entity, $this->GetOpenApispec()->components->schemas->ExposedEntity->enum);
	}
}
