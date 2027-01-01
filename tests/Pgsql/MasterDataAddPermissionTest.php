<?php

namespace Victual\Tests\Pgsql;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Victual\Controllers\Users\EntityReadPolicy;
use Victual\Controllers\Users\EntityWritePolicy;
use Victual\Services\ApiKeyService;
use Victual\Tests\Support\PgsqlSchemaTestCase;
use Victual\Tests\Support\Subprocess;

/**
 * ADR-0043's bundle grants still resolve their operation leaves. ADR-0057 moves task
 * deletion to TASKS. Chore deletion remains under MASTER_DATA_EDIT to protect history.
 *
 * Every request is its own process (tests/Pgsql/request-subprocess-helper.php), for the
 * reason MergeProductsPermissionTest gives: the authentication middleware define()s the
 * acting user.
 */
class MasterDataAddPermissionTest extends PgsqlSchemaTestCase
{
	/** The six entities decision 2 moves to MASTER_DATA_ADD. */
	private const ADD_ENTITIES = ['products', 'product_barcodes', 'locations', 'quantity_units', 'product_groups', 'shopping_locations'];

	/**
	 * Editable entities with a gate of their own, left out of the "everything else still needs
	 * MASTER_DATA_EDIT" sweep: the four domain gates AddObject already had (shopping lists,
	 * recipes, meal plan, equipment) and the two entities decision 7 moves to CHORES / TASKS.
	 */
	private const OWN_GATE_ENTITIES = [
		'shopping_list', 'shopping_lists', 'recipes', 'recipes_pos', 'recipes_nestings', 'meal_plan', 'equipment',
		'chores', 'tasks',
	];

	private static PDO $db;

	/** @var array<string,string> plaintext API keys by caller name */
	private static array $keys = [];

	private static int $locationId;
	private static int $unitId;

	/** Creates a location, a unit and callers with the permissions or built-in roles their names say, an API key for each, and the auto-add shopping list setting for selected callers. */
	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();
		self::$db = self::Pdo();

		self::$locationId = self::insertRow('locations', ['name' => 'Create Gate Location']);
		self::$unitId = self::insertRow('quantity_units', ['name' => 'Create Gate Unit']);

		$callers = [
			9710 => ['add-only', ['MASTER_DATA_ADD'], []],
			9711 => ['edit-only', ['MASTER_DATA_EDIT'], []],
			9712 => ['admin', ['ADMIN'], []],
			9713 => ['chores', ['CHORES'], []],
			9714 => ['tasks', ['TASKS'], []],
			9715 => ['child', [], ['CHILD']],
			9716 => ['adult', [], ['ADULT']],
			9717 => ['add-and-shopping', ['MASTER_DATA_ADD', 'SHOPPINGLIST_ITEMS_ADD', 'STOCK_ENTRIES_READ'], []],
			9718 => ['leaves', ['LOCATIONS_READ', 'LOCATIONS_CREATE', 'PRODUCTS_READ', 'PRODUCTS_CREATE'], []],
			9719 => ['update', ['PRODUCTS_UPDATE', 'SHOPPING_LIST_ITEMS_CREATE'], []],
			9720 => ['task-delete', ['TASKS_DELETE'], []],
			9721 => ['field-create', ['USERFIELDS_CREATE'], []],
			9722 => ['values', ['USERFIELD_VALUES_UPDATE'], []],
			9723 => ['field-editor', ['USERFIELDS_UPDATE', 'LOCATIONS_READ'], []],
			9724 => ['field-mover', ['USERFIELDS_UPDATE', 'USEROBJECTS_READ', 'PRODUCTS_READ', 'LOCATIONS_READ'], []],
			9725 => ['role-admin', [], ['ADMIN']],
			9726 => ['manager', [], ['HOUSEHOLD_MANAGER']],
			9727 => ['guest', [], ['GUEST']],
		];
		foreach ($callers as $id => [$name, $permissions, $roles])
		{
			self::$db->prepare('INSERT INTO users(id, username, password) VALUES (?, ?, ?)')->execute([$id, "create-gate-$name", 'fixture']);
			foreach ($permissions as $permission)
			{
				self::$db->prepare('INSERT INTO user_permissions (user_id, permission_id) SELECT ?, id FROM permission_hierarchy WHERE name = ?')->execute([$id, $permission]);
			}
			foreach ($roles as $role)
			{
				$assign = self::$db->prepare('INSERT INTO user_roles (user_id, role_id) SELECT ?, id FROM roles WHERE code = ? AND builtin = 1');
				$assign->execute([$id, $role]);
				self::assertSame(1, $assign->rowCount(), $role);
			}
			self::$keys[$name] = self::issueKey($id);
		}

		// The user setting that makes a product create fill the shopping list.
		foreach ([9710, 9717, 9719] as $id)
		{
			self::$db->exec("INSERT INTO user_settings (user_id, key, value) VALUES ($id, 'shopping_list_auto_add_below_min_stock_amount', '1'), ($id, 'shopping_list_auto_add_below_min_stock_amount_list_id', '1')");
		}
	}

	// ------------------------------------------------------------------------------
	// Helpers
	// ------------------------------------------------------------------------------

	/** Inserts a read-write API key for the user and returns its plaintext. */
	private static function issueKey(int $userId): string
	{
		$plaintext = bin2hex(random_bytes(25));
		$stmt = self::$db->prepare("INSERT INTO api_keys (api_key, key_hint, user_id, expires, key_type, read_only) VALUES (?, ?, ?, now() + interval '30 days', ?, 0)");
		$stmt->execute([ApiKeyService::HashKey($plaintext), substr($plaintext, -4), $userId, ApiKeyService::API_KEY_TYPE_DEFAULT]);

		return $plaintext;
	}

	/** @return array{status: int, body: mixed} */
	private static function send(string $method, string $path, string $caller, ?array $body = null): array
	{
		$spec = ['method' => $method, 'path' => $path, 'headers' => ['VICTUAL-API-KEY' => self::$keys[$caller]]];
		if ($body !== null)
		{
			$spec['body'] = $body;
		}

		$inherited = array_filter(array_merge($_SERVER, $_ENV), 'is_scalar');
		$env = array_merge($inherited, [
			'RBAC_TEST_SCHEMA' => self::Schema(),
			'PHPUNIT_DB_NAME' => getenv('PHPUNIT_DB_NAME'),
			'VICTUAL_DATAPATH' => getenv('VICTUAL_DATAPATH'),
			'PGHOST' => getenv('PGHOST'),
			'PGPORT' => getenv('PGPORT'),
			'PGUSER' => getenv('PGUSER'),
			'PGPASSWORD' => getenv('PGPASSWORD'),
			'VICTUAL_ROOT' => VICTUAL_ROOT_PATH,
		]);

		$finished = Subprocess::Completed(Subprocess::run([PHP_BINARY, __DIR__ . '/request-subprocess-helper.php', base64_encode(json_encode($spec))], $env));
		$output = $finished['stdout'];
		$errors = $finished['stderr'];

		$response = json_decode($output, true);
		self::assertIsArray($response, 'The request helper answered: ' . $output . $errors);
		if (isset($response['body']) && is_string($response['body']))
		{
			$decoded = json_decode($response['body'], true);
			if (is_array($decoded))
			{
				$response['body'] = $decoded;
			}
		}

		return $response;
	}

	/** Inserts a row built from the column map and returns the new id. */
	private static function insertRow(string $table, array $columns): int
	{
		$names = implode(', ', array_keys($columns));
		$placeholders = implode(', ', array_fill(0, count($columns), '?'));
		$statement = self::$db->prepare("INSERT INTO $table ($names) VALUES ($placeholders) RETURNING id");
		$statement->execute(array_values($columns));

		return (int)$statement->fetchColumn();
	}

	/** Inserts a product at the fixture location using the fixture unit for every unit column, and returns its id. */
	private static function insertProduct(string $name): int
	{
		return self::insertRow('products', [
			'name' => $name,
			'location_id' => self::$locationId,
			'qu_id_purchase' => self::$unitId,
			'qu_id_stock' => self::$unitId,
			'qu_id_consume' => self::$unitId,
			'qu_id_price' => self::$unitId,
		]);
	}

	/**
	 * A request body that creates one row of the entity, named $tag.
	 *
	 * @return array<string,mixed>
	 */
	private static function createBody(string $entity, string $tag): array
	{
		return match ($entity)
		{
			'products' => ['name' => $tag, 'location_id' => self::$locationId, 'qu_id_stock' => self::$unitId, 'qu_id_purchase' => self::$unitId, 'qu_id_consume' => self::$unitId, 'qu_id_price' => self::$unitId],
			'product_barcodes' => ['product_id' => self::insertProduct("$tag product"), 'barcode' => $tag],
			'chores' => ['name' => $tag, 'period_type' => 'manually'],
			'userentities' => ['name' => $tag, 'caption' => $tag],
			default => ['name' => $tag],
		};
	}

	/** The column an entity's rows are told apart by in these tests. */
	private static function nameColumn(string $entity): string
	{
		return $entity === 'product_barcodes' ? 'barcode' : 'name';
	}

	/** Counts the rows of the entity whose name column (barcode for product_barcodes) equals the tag. */
	private static function rowCount(string $entity, string $tag): int
	{
		$statement = self::$db->prepare("SELECT COUNT(*) FROM $entity WHERE " . self::nameColumn($entity) . ' = ?');
		$statement->execute([$tag]);

		return (int)$statement->fetchColumn();
	}

	/** Creates a row straight in the database, for the edit and delete refusals to target. */
	private static function seedRow(string $entity, string $tag): int
	{
		$body = self::createBody($entity, $tag);
		if ($entity === 'chores')
		{
			$body['period_type'] = 'manually';
		}

		return self::insertRow($entity, $body);
	}

	/** Row count of an entity's table, or -1 when the entity is not a plain table (a view). */
	private static function tableCount(string $entity): int
	{
		try
		{
			return (int)self::$db->query('SELECT COUNT(*) FROM ' . preg_replace('/[^a-z_]/', '', $entity))->fetchColumn();
		}
		catch (\PDOException)
		{
			return -1;
		}
	}

	private static function resource(string $entity): string
	{
		return match ($entity)
		{
			'shopping_locations' => 'STORES',
			'shopping_list' => 'SHOPPING_LIST_ITEMS',
			'recipes_pos' => 'RECIPE_INGREDIENTS',
			'recipes_nestings' => 'RECIPE_NESTINGS',
			'meal_plan' => 'MEAL_PLAN_ENTRIES',
			'product_location_min_stock' => 'PRODUCT_MINIMUM_STOCK',
			default => strtoupper($entity),
		};
	}

	/** @param array{status:int, body:mixed} $response */
	private static function assertRefused(array $response, string $permission, string $context): void
	{
		self::assertSame(403, $response['status'], "$context: " . json_encode($response['body']));
		self::assertSame("Permission missing: $permission", $response['body']['error_message'] ?? null, $context);
	}

	/** @return list<string> editable, non-labelling entities that are neither add entities nor own-gate entities */
	private static function otherEditableEntities(): array
	{
		$schemas = json_decode(file_get_contents(VICTUAL_ROOT_PATH . '/victual.openapi.json'), true)['components']['schemas'];
		$others = array_values(array_diff(
			$schemas['ExposedEntity']['enum'],
			$schemas['ExposedEntityNoEdit']['enum'],
			self::ADD_ENTITIES,
			self::OWN_GATE_ENTITIES
		));
		self::assertNotEmpty($others);
		foreach (['quantity_unit_conversions', 'batteries', 'task_categories', 'userfields', 'userentities', 'storage_classes'] as $expected)
		{
			self::assertContains($expected, $others, "Sanity: $expected is swept as an entity outside the MASTER_DATA_ADD set");
		}

		return $others;
	}

	// ------------------------------------------------------------------------------
	// Decision 2
	// ------------------------------------------------------------------------------

	/** An account holding only MASTER_DATA_ADD creates a row in each of the six add entities, getting 200 and a created_object_id. */
	public function testAddOnlyAccountCreatesEachOfTheSixEntities(): void
	{
		foreach (self::ADD_ENTITIES as $entity)
		{
			$tag = "add-only $entity";
			$response = self::send('POST', "/api/objects/$entity", 'add-only', self::createBody($entity, $tag));

			self::assertSame(200, $response['status'], "MASTER_DATA_ADD alone creates $entity: " . json_encode($response['body']));
			self::assertGreaterThan(0, (int)($response['body']['created_object_id'] ?? 0), "$entity answers created_object_id");
			self::assertSame(1, self::rowCount($entity, $tag), "The $entity row exists");
		}
	}

	/** Accounts holding only MASTER_DATA_EDIT, and ADMIN, still create a row in each of the six add entities. */
	public function testMasterDataEditOnlyAndAdminStillCreateTheSixEntities(): void
	{
		foreach (['edit-only', 'admin'] as $caller)
		{
			foreach (self::ADD_ENTITIES as $entity)
			{
				$tag = "$caller $entity";
				$response = self::send('POST', "/api/objects/$entity", $caller, self::createBody($entity, $tag));

				self::assertSame(200, $response['status'], "$caller creates $entity: " . json_encode($response['body']));
				self::assertSame(1, self::rowCount($entity, $tag), "The $entity row of $caller exists");
			}
		}
	}

	/** An add-only account gets 403 when it edits or deletes a row of any of the six entities, and the row is unchanged. */
	public function testAddOnlyAccountCannotEditOrDeleteTheSixEntities(): void
	{
		foreach (self::ADD_ENTITIES as $entity)
		{
			$tag = "keep $entity";
			$id = self::seedRow($entity, $tag);

			$edit = self::send('PUT', "/api/objects/$entity/$id", 'add-only', [self::nameColumn($entity) => "renamed $entity"]);
			self::assertRefused($edit, self::resource($entity) . '_UPDATE', "MASTER_DATA_ADD alone must not edit $entity");

			$delete = self::send('DELETE', "/api/objects/$entity/$id", 'add-only');
			self::assertRefused($delete, self::resource($entity) . '_DELETE', "MASTER_DATA_ADD alone must not delete $entity");

			self::assertSame(1, self::rowCount($entity, $tag), "The $entity row is unchanged and still there");
		}
	}

	/** An add-only account gets 403 when it creates a quantity unit conversion, and no row is written. */
	public function testAddOnlyAccountCannotCreateAConversion(): void
	{
		$productId = self::insertProduct('conversion target');
		$before = (int)self::$db->query('SELECT COUNT(*) FROM quantity_unit_conversions')->fetchColumn();
		$otherUnit = self::insertRow('quantity_units', ['name' => 'conversion other unit']);

		$response = self::send('POST', '/api/objects/quantity_unit_conversions', 'add-only', ['product_id' => $productId, 'from_qu_id' => $otherUnit, 'to_qu_id' => self::$unitId, 'factor' => 30]);

		self::assertRefused($response, 'QUANTITY_UNIT_CONVERSIONS_CREATE', 'Conversion creation stays with MASTER_DATA_EDIT');
		self::assertSame($before, (int)self::$db->query('SELECT COUNT(*) FROM quantity_unit_conversions')->fetchColumn(), 'No conversion row was written');
	}

	/** An add-only account gets 403 when it creates any editable entity outside the add set and the own-gate set, and no row is written. */
	public function testAddOnlyAccountCannotCreateAnyOtherEditableEntity(): void
	{
		foreach (self::otherEditableEntities() as $entity)
		{
			$before = self::tableCount($entity);
			$response = self::send('POST', "/api/objects/$entity", 'add-only', ['name' => "refused $entity"]);

			self::assertRefused($response, self::resource($entity) . '_CREATE', "MASTER_DATA_ADD alone must not create $entity");
			self::assertSame($before, self::tableCount($entity), "No $entity row was written");
		}
	}

	/** An add-only account gets 403 asking for MASTER_DATA_EDIT on creating each no-edit entity, because the permission gate runs before the entity check. */
	public function testAddOnlyAccountIsRefusedAtTheGateOnNoEditEntitiesToo(): void
	{
		// ExposedEntityNoEdit entities are not creatable at all, but the permission gate runs first.
		$schemas = json_decode(file_get_contents(VICTUAL_ROOT_PATH . '/victual.openapi.json'), true)['components']['schemas'];
		self::assertNotEmpty($schemas['ExposedEntityNoEdit']['enum']);
		foreach ($schemas['ExposedEntityNoEdit']['enum'] as $entity)
		{
			self::assertRefused(self::send('POST', "/api/objects/$entity", 'add-only', ['name' => "refused $entity"]), 'MASTER_DATA_EDIT', "MASTER_DATA_ADD alone is refused at the gate for the no-edit entity $entity");
		}
	}

	/** MASTER_DATA_EDIT and ADMIN pass the create gate (no 403, no 5xx) for every other editable entity, except that userfields and userentities refuse an edit-only account with 403 naming the missing leaf. */
	public function testMasterDataEditOnlyAndAdminReachTheBodyOfEveryOtherEntity(): void
	{
		// A permitted caller is not answered 403 by the gate. The body is empty on purpose, so
		// the answer is 400 or 200 depending on the entity, and the userfields / userentities
		// pair additionally needs ADMIN, which only the admin account holds.
		foreach (self::otherEditableEntities() as $entity)
		{
			$requiresAdmin = in_array($entity, ['userfields', 'userentities'], true);
			$editOnly = self::send('POST', "/api/objects/$entity", 'edit-only', ['name' => "edit-only $entity"]);
			if ($requiresAdmin)
			{
				self::assertRefused($editOnly, self::resource($entity) . '_CREATE', "MASTER_DATA_EDIT alone must not create $entity");
			}
			else
			{
				self::assertLessThan(500, $editOnly['status'], "MASTER_DATA_EDIT passes the gate for $entity (status {$editOnly['status']}): " . json_encode($editOnly['body']));
				self::assertNotSame(403, $editOnly['status'], "MASTER_DATA_EDIT passes the gate for $entity");
			}

			$admin = self::send('POST', "/api/objects/$entity", 'admin', ['name' => "admin $entity"]);
			self::assertLessThan(500, $admin['status'], "ADMIN passes the gate for $entity (status {$admin['status']}): " . json_encode($admin['body']));
			self::assertNotSame(403, $admin['status'], "ADMIN passes the gate for $entity");
		}
	}

	// ------------------------------------------------------------------------------
	// Decision 7
	// ------------------------------------------------------------------------------

	/** A CHORES holder creates and edits chores, and a TASKS holder creates and edits tasks, including rows made by others, without MASTER_DATA_EDIT; only tasks can be deleted with those grants. */
	public function testChoresAndTasksAreCreatedAndEditedUnderTheirOwnPermission(): void
	{
		foreach (['chores' => ['chores', 'CHORES'], 'tasks' => ['tasks', 'TASKS']] as $caller => [$entity, $permission])
		{
			$tag = "$caller holder $entity";
			$create = self::send('POST', "/api/objects/$entity", $caller, self::createBody($entity, $tag));
			self::assertSame(200, $create['status'], "$permission without MASTER_DATA_EDIT creates $entity: " . json_encode($create['body']));
			$id = (int)$create['body']['created_object_id'];
			self::assertSame(1, self::rowCount($entity, $tag));

			// Edit is open to the permission holder whoever created the row (decision 7).
			$foreign = self::seedRow($entity, "$tag foreign");
			foreach ([$id, $foreign] as $target)
			{
				$edit = self::send('PUT', "/api/objects/$entity/$target", $caller, ['name' => "$tag edited $target"]);
				self::assertSame(204, $edit['status'], "$permission without MASTER_DATA_EDIT edits $entity $target: " . json_encode($edit['body']));
				self::assertSame(1, self::rowCount($entity, "$tag edited $target"));
			}

			$delete = self::send('DELETE', "/api/objects/$entity/$id", $caller);
			if ($entity === 'tasks')
			{
				self::assertSame(204, $delete['status']);
				self::assertSame(0, self::rowCount($entity, "$tag edited $id"));
			}
			else
			{
				self::assertRefused($delete, 'CHORES_DELETE', 'Chore history is protected');
				self::assertSame(1, self::rowCount($entity, "$tag edited $id"));
			}
		}
	}

	/** A TASKS holder cannot create chores and a CHORES holder cannot create tasks; both get 403 and no row is written. */
	public function testHoldingOnlyTheOtherDomainPermissionIsNotEnough(): void
	{
		$chores = self::tableCount('chores');
		$tasks = self::tableCount('tasks');
		self::assertRefused(self::send('POST', '/api/objects/chores', 'tasks', self::createBody('chores', 'tasks creates chore')), 'CHORES_CREATE', 'TASKS must not create chores');
		self::assertRefused(self::send('POST', '/api/objects/tasks', 'chores', self::createBody('tasks', 'chores creates task')), 'TASKS_CREATE', 'CHORES must not create tasks');
		self::assertSame($chores, self::tableCount('chores'), 'No chore row was written');
		self::assertSame($tasks, self::tableCount('tasks'), 'No task row was written');
	}

	/** Plan 42. Each letter grants create, read, update or delete on the named entity. */
	public static function householdObjects(): iterable
	{
		$callers = ['role-admin', 'manager', 'adult', 'child', 'guest'];
		$access = [
			'products' =>           ['CRUD', 'CRUD', 'R',    'R',   'R'],
			'locations' =>          ['CRUD', 'CRUD', 'R',    'R',   'R'],
			'shopping_locations' => ['CRUD', 'CRUD', 'R',    'R',   'R'],
			'shopping_lists' =>     ['CRUD', 'CRUD', 'CRUD', 'CRU', ''],
			'chores' =>             ['CRUD', 'CRUD', 'CRU',  'R',   ''],
			'tasks' =>              ['CRUD', 'CRUD', 'CRUD', 'R',   ''],
			'userentities' =>       ['CRUD', 'R',    'R',    'R',   'R'],
		];
		foreach ($access as $entity => $operations)
		{
			foreach (array_combine($callers, $operations) as $caller => $allowed)
			{
				yield "$caller $entity" => [$caller, $entity, $allowed];
			}
		}
	}

	#[DataProvider('householdObjects')]
	public function testHouseholdRoleObjectAccess(string $caller, string $entity, string $allowed): void
	{
		$path = "/api/objects/$entity";
		$tag = str_replace('-', '_', "{$caller}_$entity");
		$resource = self::resource($entity);
		$create = self::send('POST', $path, $caller, self::createBody($entity, $tag));
		if (str_contains($allowed, 'C'))
		{
			self::assertSame(200, $create['status'], json_encode($create['body']));
			$id = (int)$create['body']['created_object_id'];
		}
		else
		{
			self::assertRefused($create, $resource . '_CREATE', $tag);
			self::assertSame(0, self::rowCount($entity, $tag));
			$id = self::seedRow($entity, $tag);
		}

		$row = "$path/$id";
		$storedName = fn () => self::$db->query("SELECT name FROM $entity WHERE id = $id")->fetchColumn();
		self::assertSame($tag, $storedName());
		$read = self::send('GET', $row, $caller);
		if (str_contains($allowed, 'R'))
		{
			self::assertSame(200, $read['status'], json_encode($read['body']));
			self::assertSame($tag, $read['body']['name']);
		}
		else
		{
			self::assertRefused($read, $resource . '_READ', $tag);
		}

		$edit = self::send('PUT', $row, $caller, ['name' => $tag . '_edited']);
		if (str_contains($allowed, 'U'))
		{
			self::assertSame(204, $edit['status'], json_encode($edit['body']));
			$tag .= '_edited';
		}
		else
		{
			self::assertRefused($edit, $resource . '_UPDATE', $tag);
		}
		self::assertSame($tag, $storedName());

		$delete = self::send('DELETE', $row, $caller);
		if (str_contains($allowed, 'D'))
		{
			self::assertSame(204, $delete['status'], json_encode($delete['body']));
			self::assertFalse($storedName());
		}
		else
		{
			self::assertRefused($delete, $resource . '_DELETE', $tag);
			self::assertSame($tag, $storedName());
		}
	}

	/** An account with MASTER_DATA_EDIT but without CHORES or TASKS is refused creating and editing chores and tasks, while ADMIN can create, edit and delete them. */
	public function testMasterDataEditAloneNoLongerCreatesChoresOrTasks(): void
	{
		// CHORES and TASKS are not below MASTER_DATA_EDIT, so decision 7 takes create and edit
		// away from an account that holds MASTER_DATA_EDIT without them. ADMIN resolves both.
		foreach (['chores' => 'CHORES', 'tasks' => 'TASKS'] as $entity => $permission)
		{
			self::assertRefused(self::send('POST', "/api/objects/$entity", 'edit-only', self::createBody($entity, "edit-only $entity")), $permission . '_CREATE', "MASTER_DATA_EDIT alone must not create $entity");
			$id = self::seedRow($entity, "edit-only target $entity");
			self::assertRefused(self::send('PUT', "/api/objects/$entity/$id", 'edit-only', ['name' => 'x']), $permission . '_UPDATE', "MASTER_DATA_EDIT alone must not edit $entity");

			$admin = self::send('POST', "/api/objects/$entity", 'admin', self::createBody($entity, "admin $entity"));
			self::assertSame(200, $admin['status'], "ADMIN creates $entity");
			self::assertSame(204, self::send('PUT', "/api/objects/$entity/$id", 'admin', ['name' => "admin edited $entity"])['status'], "ADMIN edits $entity");
			self::assertSame(204, self::send('DELETE', "/api/objects/$entity/$id", 'admin')['status'], "ADMIN deletes $entity");
		}
	}

	public function testTaskAndChoreDeletesUseDifferentGrants(): void
	{
		$task = self::seedRow('tasks', 'delete task');
		$chore = self::seedRow('chores', 'delete chore');
		foreach (['edit-only', 'child'] as $caller)
		{
			self::assertRefused(self::send('DELETE', "/api/objects/tasks/$task", $caller), 'TASKS_DELETE', $caller);
		}
		self::assertRefused(self::send('DELETE', "/api/objects/chores/$chore", 'task-delete'), 'CHORES_DELETE', 'tasks only');
		self::assertSame(204, self::send('DELETE', "/api/objects/tasks/$task", 'task-delete')['status']);
		self::assertSame(204, self::send('DELETE', "/api/objects/chores/$chore", 'edit-only')['status']);
	}

	public function testEveryEditableResourceHasAllFourCatalogLeaves(): void
	{
		$schemas = json_decode(file_get_contents(VICTUAL_ROOT_PATH . '/victual.openapi.json'), true)['components']['schemas'];
		$editable = array_diff($schemas['ExposedEntity']['enum'], $schemas['ExposedEntityNoEdit']['enum']);
		$deletable = array_diff($schemas['ExposedEntity']['enum'], $schemas['ExposedEntityNoDelete']['enum']);
		self::assertEqualsCanonicalizing($editable, array_keys(EntityWritePolicy::PERMISSIONS));
		self::assertEqualsCanonicalizing([...$editable, 'api_keys'], $deletable);
		$catalog = self::$db->query('SELECT name FROM permission_catalog_leaves()')->fetchAll(PDO::FETCH_COLUMN);
		foreach (EntityReadPolicy::PERMISSIONS as $entity => $read)
		{
			if ($entity !== 'api_keys')
			{
				self::assertContains($read, $catalog, $entity);
				self::assertStringEndsWith('_READ', $read, $entity);
			}
		}
		foreach ($editable as $entity)
		{
			$resource = self::resource($entity);
			self::assertSame($resource . '_READ', EntityReadPolicy::PERMISSIONS[$entity]);
			$writes = EntityWritePolicy::PERMISSIONS[$entity];
			self::assertSame(['POST' => $resource . '_CREATE', 'PUT' => $resource . '_UPDATE', 'DELETE' => $resource . '_DELETE'], $writes);
			self::assertSame([], array_diff($writes, $catalog));
		}
	}

	public function testDefinitionCreateAndValueUpdateAreSeparateGrants(): void
	{
		$field = ['entity' => 'locations', 'name' => 'piece3_note', 'caption' => 'Note', 'type' => 'text-single-line'];
		$created = self::send('POST', '/api/objects/userfields', 'field-create', $field);
		self::assertSame(200, $created['status'], json_encode($created['body']));
		$path = '/api/userfields/locations/' . self::$locationId;
		self::assertRefused(self::send('PUT', $path, 'field-create', ['piece3_note' => 'denied']), 'USERFIELD_VALUES_UPDATE', 'definition only');
		self::assertSame(204, self::send('PUT', $path, 'values', ['piece3_note' => 'visible'])['status']);
		self::assertRefused(self::send('GET', $path, 'values'), 'LOCATIONS_READ', 'write only');
		self::assertSame('visible', self::send('GET', $path, 'leaves')['body']['piece3_note']);
	}

	public function testMovingAFieldRequiresReadAccessToItsOriginalValues(): void
	{
		$entityId = self::insertRow('userentities', ['name' => 'gate', 'caption' => 'Gate']);
		$objectId = self::insertRow('userobjects', ['userentity_id' => $entityId]);
		$productId = self::insertProduct('Field move source');
		foreach (['userentity-gate' => [$objectId, 'USEROBJECTS_READ'], 'products' => [$productId, 'PRODUCTS_READ']] as $source => [$id, $permission])
		{
			$name = 'move_note_' . $id . '_' . strtolower($permission);
			$field = self::insertRow('userfields', ['entity' => $source, 'name' => $name, 'caption' => 'Note', 'type' => 'text-single-line']);
			self::insertRow('userfield_values', ['field_id' => $field, 'object_id' => $id, 'value' => 'Private note']);
			$path = '/api/objects/userfields/' . $field;
			$target = '/api/userfields/locations/' . $id;
			// A form may submit the unchanged entity with a caption edit.
			self::assertSame(204, self::send('PUT', $path, 'field-editor', ['entity' => $source, 'caption' => 'Edited'])['status']);
			self::assertRefused(self::send('PUT', $path, 'field-editor', ['entity' => 'locations', 'caption' => 'Moved']), $permission, $source);
			self::assertSame([$source, 'Edited'], self::$db->query("SELECT entity, caption FROM userfields WHERE id = $field")->fetch(PDO::FETCH_NUM));
			self::assertSame('Private note', self::send('GET', "/api/userfields/$source/$id", 'field-mover')['body'][$name]);
			$before = self::send('GET', $target, 'field-editor');
			self::assertSame(200, $before['status']);
			self::assertArrayNotHasKey($name, $before['body']);

			self::assertSame(204, self::send('PUT', $path, 'field-mover', ['entity' => 'locations'])['status']);
			self::assertSame('Private note', self::send('GET', $target, 'field-editor')['body'][$name]);
		}
	}

	public function testMovingAFieldAlsoRequiresAReadableTarget(): void
	{
		$field = self::insertRow('userfields', ['entity' => 'locations', 'name' => 'move_target', 'caption' => 'Note', 'type' => 'text-single-line']);
		$path = '/api/objects/userfields/' . $field;
		self::assertRefused(self::send('PUT', $path, 'field-editor', ['entity' => 'products']), 'PRODUCTS_READ', 'destination');
		self::assertSame(403, self::send('PUT', $path, 'admin', ['entity' => 'api_keys'])['status']);
		self::assertSame(400, self::send('PUT', $path, 'admin', ['entity' => 'unknown_entity'])['status']);
		self::assertSame(400, self::send('PUT', $path, 'admin', ['entity' => null])['status']);
		self::assertSame('locations', self::$db->query("SELECT entity FROM userfields WHERE id = $field")->fetchColumn());
	}

	public function testLocationAndProductLeavesWorkWithoutTheirParents(): void
	{
		foreach (['locations', 'products'] as $entity)
		{
			$path = "/api/objects/$entity";
			$tag = "Leaf only $entity";
			$created = self::send('POST', $path, 'leaves', self::createBody($entity, $tag));
			self::assertSame(200, $created['status']);
			$row = $path . '/' . $created['body']['created_object_id'];
			self::assertSame(200, self::send('GET', $path, 'leaves')['status']);
			self::assertSame($tag, self::send('GET', $row, 'leaves')['body']['name']);
			self::assertRefused(self::send('PUT', $row, 'leaves', ['name' => 'changed']), strtoupper($entity) . '_UPDATE', $row);
			self::assertRefused(self::send('DELETE', $row, 'leaves'), strtoupper($entity) . '_DELETE', $row);
		}
		self::assertRefused(self::send('GET', '/api/objects/locations_resolved', 'update'), 'LOCATIONS_READ', 'view');
		self::assertSame(200, self::send('GET', '/api/objects/locations_resolved', 'leaves')['status']);
		self::assertRefused(self::send('GET', '/api/objects/product_barcodes', 'leaves'), 'PRODUCT_BARCODES_READ', 'sibling');
	}

	public function testProductUpdateAloneCannotChangeShoppingItems(): void
	{
		$id = self::insertProduct('no automatic add on edit');
		$response = self::send('PUT', "/api/objects/products/$id", 'update', ['min_stock_amount' => 4]);
		self::assertSame(204, $response['status']);
		self::assertSame(0, self::shoppingListRows($id));
	}

	// ------------------------------------------------------------------------------
	// Shopping-list side effect of creating a product
	// ------------------------------------------------------------------------------

	/** Creates a product with a minimum stock of 3 through the API as the caller, expects 200, and returns the new product id. */
	private function createBelowMinStockProduct(string $caller, string $name): int
	{
		$body = self::createBody('products', $name) + ['min_stock_amount' => 3];
		$response = self::send('POST', '/api/objects/products', $caller, $body);
		self::assertSame(200, $response['status'], "$caller creates the product: " . json_encode($response['body']));

		return (int)$response['body']['created_object_id'];
	}

	/** Counts the shopping_list rows for a product. */
	private static function shoppingListRows(int $productId): int
	{
		return (int)self::$db->query("SELECT COUNT(*) FROM shopping_list WHERE product_id = $productId")->fetchColumn();
	}

	/** Creating a product below its minimum stock adds it to the shopping list when the caller holds SHOPPINGLIST_ITEMS_ADD. */
	public function testCreatingAProductFillsTheShoppingListForACallerWithShoppinglistItemsAdd(): void
	{
		$productId = $this->createBelowMinStockProduct('add-and-shopping', 'auto-add with shopping list right');

		self::assertSame(1, self::shoppingListRows($productId), 'The below-min-stock product was added to the shopping list');
	}

	/** Without SHOPPINGLIST_ITEMS_ADD the product is still created, but no shopping_list row is written. */
	public function testCreatingAProductWithoutShoppinglistItemsAddCreatesItAndWritesNoShoppingListRow(): void
	{
		$before = (int)self::$db->query('SELECT COUNT(*) FROM shopping_list')->fetchColumn();
		$productId = $this->createBelowMinStockProduct('add-only', 'auto-add without shopping list right');

		self::assertSame(1, self::rowCount('products', 'auto-add without shopping list right'), 'The product exists');
		self::assertSame(0, self::shoppingListRows($productId), 'No shopping_list row for the product');
		self::assertSame($before, (int)self::$db->query('SELECT COUNT(*) FROM shopping_list')->fetchColumn(), 'No shopping_list row was written at all');
	}
}
