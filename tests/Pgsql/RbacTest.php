<?php

namespace Victual\Tests\Pgsql;

use PDO;
use PHPUnit\Framework\Attributes\Depends;
use Slim\Exception\HttpException;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Victual\Controllers\Api\FilesApiController;
use Victual\Controllers\Api\GenericEntityApiController;
use Victual\Controllers\Api\RolesApiController;
use Victual\Controllers\Api\UsersApiController;
use Victual\Controllers\Users\EntityReadPolicy;
use Victual\Controllers\Users\User;
use Victual\Controllers\UsersController;
use Victual\Services\RolesService;
use Victual\Services\UsersService;
use Victual\Tests\Support\Operation;
use Victual\Tests\Support\PgsqlSchemaTestCase;
use Victual\Tests\Support\RouteInventory;
use Victual\Tests\Support\Subprocess;

/**
 * ADR-0025 spike 2: the largest bespoke phase (its own check()/status() helpers, session
 * and permission fixtures) ported to PHPUnit with the same assertions, run under
 * "run-tests.sh rbac". This is a port of .devtools/pgsql/rbac-tests.php, not a rewrite
 * into independent unit tests: the original script is one long scenario against a
 * database it mutates as it goes (a role assigned in one section is read back in the
 * next, a user created in one section is reseeded in a later one), and that is also what
 * a real household's history looks like - so these test methods keep that shape, run in
 * their declared order (PHPUnit's default, unchanged here) and share state through
 * private static properties the way the original shared it through local variables.
 * Five scenarios (the three default-role cases and the two own-picture exceptions)
 * still run as their own process for the reason given in
 * tests/Pgsql/rbac-subprocess-helper.php's header, exactly as they did before the port.
 */
class RbacTest extends PgsqlSchemaTestCase
{
	/**
	 * Issue #521 (M21): every controller class behind a registered GET route, derived from
	 * RouteInventory rather than hand-copied, must appear in exactly one of the two lists
	 * below - PROTECTED_CONTROLLERS (swept here: every GET method on the controller must
	 * refuse without any grant, verified by testRoutedReadsRefuseWithoutGrants()) or
	 * EXCEPTED_GET_CONTROLLERS (documented reason, no grant-refusal assumed).
	 * testEveryGetRouteControllerIsSweptOrExcepted() asserts the partition is complete and
	 * that no excepted entry has gone stale (a controller no longer behind any GET route).
	 *
	 * Every method of a listed controller is assumed uniformly gated - true for every
	 * entry below, each checked by reading the controller's source (grep for
	 * CheckPermission) rather than assumed from its name. A controller with a mix of gated
	 * and self-scoped GET methods (UsersController, UsersApiController, RolesApiController,
	 * LabelsApiController, LabelPrintersApiController, LabelTemplatesApiController) is
	 * excepted instead, with the mix explained, rather than forced into this uniform sweep.
	 */
	private const PROTECTED_CONTROLLERS = [
		'StockController', 'StockReportsController', 'RecipesController', 'ChoresController',
		'TasksController', 'StockApiController', 'RecipesApiController', 'ChoresApiController',
		'TasksApiController', 'PrintApiController',
		// ADR-0040: every consumption recipe route needs STOCK_VIEW before the service is reached.
		'ConsumptionRecipesApiController', 'ConsumptionRecipesController', 'ConsumptionEventsApiController',
		// Issue #700: the reconciliation inbox is a shell page that needs STOCK_VIEW; its data comes from the events API above.
		'ConsumptionInboxController',
		// ADR-0042 (issue #701): every refill route needs STOCK_VIEW before the service is reached.
		'ConsumptionRefillsApiController', 'ConsumptionRefillsController',
		// ADR-0035 (2026-09-29): BATTERIES_VIEW/CALENDAR_VIEW/EQUIPMENT_VIEW now gate every
		// GET method of these five, uniformly refusing without the grant, the same as every
		// other entry above - closing the FINDINGs this class used to except them for.
		'BatteriesController', 'BatteriesApiController', 'CalendarController', 'CalendarApiController',
		'EquipmentController',
	];

	/**
	 * Controller classes behind a GET route that testRoutedReadsRefuseWithoutGrants()
	 * deliberately does not sweep, and why. A `FINDING:` reason is a genuine gap this issue
	 * surfaced - reported to the master rather than fixed here (out of this issue's scope) -
	 * everything else is a documented, verified reason the blanket "refuses without any
	 * grant" assumption does not apply.
	 */
	private const EXCEPTED_GET_CONTROLLERS = [
		// Pre-authentication or data-free: reachable before login, or serving no household
		// data (the SPA shell, static informational pages, the API's own documentation).
		'LoginController' => 'Pre-authentication pages (login form itself)',
		'SystemController' => 'Root/about/manifest/barcode-scanner-testing carry no household data',
		'SystemApiController' => 'GetConfig is a deliberate, documented allowlist of non-sensitive settings (SystemApiController::EXPOSED_SETTINGS); GetSystemInfo/GetSystemTime/GetDbChangedTime/GetLocalizationStrings carry no household data either, and GetSystemInfo leaves its server environment fields out for a caller without SYSTEM_INFO_READ (ApplicationService::ENVIRONMENT_FIELDS)',
		'OpenApiController' => 'ApiKeysList is the caller\'s own keys (self-scoped); DocumentationSpec/DocumentationUi describe the API shape, not data',

		// Label page permissions are exercised by HouseholdPagesTest.
		'LabelPrintJobsController' => 'The monitor and printer pages check the reads in LabelPermissions',
		'LabelTemplatesController' => 'The list and editor check the reads in LabelPermissions',

		// Mixed gated/self-scoped controllers: the gated methods are individually verified
		// (grep for User::CheckPermission), and the self-scoped ones return only the calling
		// session's own data by design, matching UsersApiController::CurrentUser's pattern.
		'UsersController' => 'PermissionList/UsersList/RolesList/RoleEditForm require USERS_READ, UserEditForm requires USERS_CREATE or USERS_EDIT(_SELF); UserSettings is the caller\'s own settings page (self-scoped)',
		'UsersApiController' => 'GetUsers/ListPermissions require USERS_READ and ListAuthAudit its child AUTH_AUDIT_VIEW; CurrentUser/CurrentUserCapabilities/GetUserSettings/GetUserSetting are the caller\'s own data (self-scoped)',
		'IdentitiesController' => 'IdentitiesPage and Callback go through IdentitiesApiController::CheckMayManage',
		'IdentitiesApiController' => 'ListIdentities requires USERS_EDIT_SELF for the caller\'s own links, and USER_ACCOUNTS_UPDATE and the right to administer the user for another\'s; without OAUTH_ISSUER, as in this phase, everything answers 404, so OAuthTest covers the refusals',
		'LoginRequirementController' => 'SettingsPage goes through LoginRequirementApiController::CheckAccess, which requires ADMIN',
		'LoginRequirementApiController' => 'GetRequirement requires ADMIN through CheckAccess; without OAUTH_ISSUER, as in this phase, it answers 404, so OAuthLoginTest covers the refusal',
		'ConnectedAppsController' => 'ConnectedAppsPage lists the caller\'s own connected apps (self-scoped)',
		'ConnectedAppsApiController' => 'ListConnectedApps is the caller\'s own data (self-scoped)',
		'ServiceAccountsApiController' => 'Inventory requires SERVICE_ACCOUNTS_MANAGE',
		'GroupsApiController' => 'ListGroups and GetGroup check GROUPS_READ directly',
		'RolesApiController' => 'Role reads check ROLES_READ or ROLE_PERMISSIONS_READ directly',
		'LabelsApiController' => 'Context and resolution check the target reads. Operate checks each action and fresh captures check each field',
		'LabelPrintersApiController' => 'Dispatch checks printer, worker, driver or job grants by route name',
		'LabelTemplatesApiController' => 'Dispatch checks template and asset grants by route name. PreviewImage checks render and live data reads',

		// Machine-credential authenticated, not household-permission gated - the paired
		// render worker's own crypto material stands in for a permission check, the same
		// distinction ContractTest's class docblock draws for excluding the label subsystem.
		'LabelRenderApiController' => 'Authenticated by paired render-worker credentials (LabelWorkerCredentialService), not a household permission - see ContractTest\'s docblock on the same subsystem',

		// Already swept by a derived (not hand-written) sweep elsewhere in this file.
		'GenericEntityApiController' => 'Covered by testExposedEntityReadPoliciesRequireGrant(), derived from victual.openapi.json\'s ExposedEntity enum',
		'FilesApiController' => 'Covered by testFileGroupReadPolicies(), derived from victual.openapi.json\'s FileGroups enum',

		'GenericEntityController' => 'ViewPermissionGatingTest checks list, create and edit permissions separately (plan 42 piece 3)',
	];

	private static PDO $db;
	private static \DI\Container $container;
	private static RolesApiController $roleApi;
	private static UsersApiController $userApi;
	private static FilesApiController $files;
	private static RolesService $roles;
	private static int $editor;
	private static int $newUserId;

	/**
	 * Opens the schema connection and builds the roles service, a minimal DI container with a
	 * view and URL manager, and the roles, users and files API controllers.
	 */
	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();

		self::$db = self::Pdo();
		self::$roles = RolesService::GetInstance();
		self::$container = new \DI\Container();
		self::$container->set('view', new \Victual\Helpers\SlimBladeView(VICTUAL_ROOT_PATH . '/views', VICTUAL_DATAPATH));
		self::$container->set('UrlManager', new \Victual\Helpers\UrlManager(''));
		self::$roleApi = new RolesApiController(self::$container);
		self::$userApi = new UsersApiController(self::$container);
		self::$files = new FilesApiController(self::$container);
	}

	/** Builds a PSR-7 request to the API with the given method and parsed body. */
	private static function request(string $method = 'GET', $body = null)
	{
		return (new ServerRequestFactory())->createServerRequest($method, 'http://localhost/api')->withParsedBody($body);
	}

	/**
	 * Runs $work, takes the status of the response or of the HttpException it throws, asserts
	 * it equals $expected, and returns the response (null on an exception).
	 */
	private function expectStatus(callable $work, int $expected, string $message)
	{
		try { $response = $work(); $actual = $response->getStatusCode(); }
		catch (HttpException $e) { $actual = $e->getCode(); $response = null; }
		self::assertSame($expected, $actual, "$message: expected $expected, got $actual " . ($response === null ? '' : (string)$response->getBody()));
		return $response;
	}

	/** Replaces user 9000's direct permissions with the named ones and removes its roles. */
	private static function grant(array $names): void
	{
		self::$db->exec('DELETE FROM user_permissions WHERE user_id = 9000; DELETE FROM user_roles WHERE user_id = 9000');
		$stmt = self::$db->prepare('INSERT INTO user_permissions (user_id, permission_id) SELECT 9000, id FROM permission_hierarchy WHERE name = ?');
		foreach ($names as $name) $stmt->execute([$name]);
	}

	/** Returns the id of the role with the given code. */
	private static function roleId(string $code): int
	{
		$stmt = self::$db->prepare('SELECT id FROM roles WHERE code = ?'); $stmt->execute([$code]);
		return (int)$stmt->fetchColumn();
	}

	/** Returns the id of the named permission in the hierarchy. */
	private static function permissionId(string $name): int
	{
		$stmt = self::$db->prepare('SELECT id FROM permission_hierarchy WHERE name = ?'); $stmt->execute([$name]);
		return (int)$stmt->fetchColumn();
	}

	/** Runs the given rbac-subprocess-helper.php scenario against this class's own database. */
	private static function runSubprocess(array $args): array
	{
		// $_SERVER carries non-scalar entries (argv among them) that proc_open's env
		// conversion cannot stringify, so only scalar inherited values are passed through.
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
		$finished = Subprocess::Completed(Subprocess::run(array_merge([PHP_BINARY, __DIR__ . '/rbac-subprocess-helper.php'], $args), $env));
		$output = $finished['stdout'];
		$errors = $finished['stderr'];
		$exit = $finished['exit'];
		return [$exit, $output, $errors];
	}

	/**
	 * Proves a fresh database has no user_roles rows, five built-in roles (migration 0320 adds
	 * HOUSEHOLD_MANAGER), six _VIEW
	 * permissions backfilled for the first admin, and one MASTER_DATA_ADD permission nested
	 * under MASTER_DATA_EDIT.
	 */
	public function testFreshDatabaseState(): void
	{
		self::assertSame(0, (int)self::$db->query('SELECT COUNT(*) FROM user_roles')->fetchColumn(), 'Fresh user_roles is empty');
		self::assertSame(5, (int)self::$db->query('SELECT COUNT(*) FROM roles WHERE builtin = 1')->fetchColumn(), 'Five built-in roles');
		self::assertSame(6, (int)self::$db->query("SELECT COUNT(*) FROM user_permissions up JOIN permission_hierarchy p ON p.id=up.permission_id WHERE up.user_id=1 AND p.name LIKE '%_VIEW'")->fetchColumn(), 'Existing admin receives all six backfill leaves');

		// ADR-0043 decision 1 (issue 742): migration 0308 adds MASTER_DATA_ADD as a child of
		// MASTER_DATA_EDIT, so a fresh install carries it without InitialDataSeeder naming it.
		$parent = self::$db->query("SELECT c.name FROM permission_hierarchy p JOIN permission_hierarchy c ON c.id = p.parent WHERE p.name = 'MASTER_DATA_ADD'")->fetchColumn();
		self::assertSame('MASTER_DATA_EDIT', $parent, 'MASTER_DATA_ADD exists on a fresh database, nested under MASTER_DATA_EDIT');
		self::assertSame(1, (int)self::$db->query("SELECT COUNT(*) FROM permission_hierarchy WHERE name = 'MASTER_DATA_ADD'")->fetchColumn(), 'Exactly one MASTER_DATA_ADD row');
	}

	/**
	 * Creates the caller, target and admin fixture users (ids 9000 to 9002) that the later
	 * tests use; the admin gets the ADMIN role and a picture name.
	 */
	public function testSeedFixtureUsers(): void
	{
		self::$db->exec("INSERT INTO users(id, username, password) VALUES (9000, 'rbac-caller', 'fixture'), (9001, 'rbac-target', 'fixture'), (9002, 'rbac-admin', 'fixture')");
		self::$db->exec('INSERT INTO user_roles(user_id, role_id) VALUES (9002, ' . self::roleId('ADMIN') . ')');
		self::$db->exec("UPDATE users SET picture_file_name='protected.png' WHERE id=9002");
		self::assertSame(3, (int)self::$db->query('SELECT COUNT(*) FROM users WHERE id IN (9000, 9001, 9002)')->fetchColumn(), 'Fixture users seeded');
	}

	/** The short class name RouteInventory reports an Operation's controller under - e.g. "StockController" from "Victual\Controllers\StockController". */
	private static function shortControllerName(string $fullyQualified): string
	{
		return substr($fullyQualified, strrpos($fullyQualified, '\\') + 1);
	}

	/**
	 * Every {placeholder} in a route pattern, filled with the dummy value 1 - fine for every
	 * PROTECTED_CONTROLLERS route, none of which constrains a placeholder to a non-numeric
	 * shape (that only happens on the /api side - see PathParameterMiddleware).
	 *
	 * @return array<string, int>
	 */
	private static function dummyPathArgs(string $pattern): array
	{
		preg_match_all('/\{([^}]+)\}/', $pattern, $params);

		return array_fill_keys($params[1], 1);
	}

	/**
	 * Issue #521 (M21): the sweep this class docblock describes, over PROTECTED_CONTROLLERS.
	 * The route list comes from RouteInventory - the live Slim route table - rather than a
	 * regular expression read over routes.php's source text, so a route registered any way
	 * other than the one literal pattern the old regex matched (a different quote style, a
	 * route added via a helper, a Post() typo like the one plan 14 already found once) is not
	 * silently skipped.
	 */
	#[Depends('testSeedFixtureUsers')]
	public function testRoutedReadsRefuseWithoutGrants(): void
	{
		self::grant([]);

		$swept = 0;
		foreach (RouteInventory::All() as $operation)
		{
			if ($operation->Method !== 'GET' || $operation->ControllerClass === null)
			{
				continue;
			}

			$controllerName = self::shortControllerName($operation->ControllerClass);
			if (!in_array($controllerName, self::PROTECTED_CONTROLLERS, true))
			{
				continue;
			}

			$controller = new ($operation->ControllerClass)(self::$container);
			$method = $operation->ControllerMethod;
			$args = self::dummyPathArgs($operation->Path);
			$this->expectStatus(fn() => $controller->$method(self::request(), new Response(), $args), 403, "$controllerName::$method refuses no grants");
			$swept++;
		}

		self::assertGreaterThan(0, $swept, 'Sanity: the protected-controller sweep matched no routes - RouteInventory or PROTECTED_CONTROLLERS likely drifted');
	}

	/**
	 * Issue #521 (M21)'s completeness leg: every controller class behind a registered GET
	 * route is accounted for, either swept above or excepted with a reason - so a new
	 * controller (or a route moved onto an existing one this sweep does not already cover)
	 * fails here until it is one or the other, rather than silently falling through a hand
	 * list nobody updated.
	 */
	public function testEveryGetRouteControllerIsSweptOrExcepted(): void
	{
		$registered = [];
		foreach (RouteInventory::All() as $operation)
		{
			if ($operation->Method === 'GET' && $operation->ControllerClass !== null)
			{
				$registered[self::shortControllerName($operation->ControllerClass)] = true;
			}
		}
		$registered = array_keys($registered);
		sort($registered);

		$excepted = array_keys(self::EXCEPTED_GET_CONTROLLERS);

		$overlap = array_intersect(self::PROTECTED_CONTROLLERS, $excepted);
		self::assertSame([], $overlap, 'Controller(s) listed in both PROTECTED_CONTROLLERS and EXCEPTED_GET_CONTROLLERS: ' . implode(', ', $overlap));

		$accounted = array_merge(self::PROTECTED_CONTROLLERS, $excepted);
		sort($accounted);

		$unaccounted = array_diff($registered, $accounted);
		self::assertSame(
			[],
			$unaccounted,
			'Controller(s) behind a registered GET route are neither swept (PROTECTED_CONTROLLERS) nor '
				. 'excepted (EXCEPTED_GET_CONTROLLERS): ' . implode(', ', $unaccounted)
		);

		// Stale exceptions: an excepted controller no route registers any more should be
		// removed rather than left to document a route that no longer exists.
		$stale = array_diff($excepted, $registered);
		self::assertSame(
			[],
			$stale,
			'EXCEPTED_GET_CONTROLLERS names a controller no longer behind any registered GET route - remove the stale exception: '
				. implode(', ', $stale)
		);
	}

	/**
	 * Proves every ExposedEntity in the OpenAPI spec has an explicit read policy, and that each
	 * entity with a required permission is refused with 403 for list, single-object and
	 * userfield reads when the caller holds no grant.
	 */
	#[Depends('testRoutedReadsRefuseWithoutGrants')]
	public function testExposedEntityReadPoliciesRequireGrant(): void
	{
		$spec = json_decode(file_get_contents(VICTUAL_ROOT_PATH . '/victual.openapi.json'), true);
		foreach ($spec['components']['schemas']['ExposedEntity']['enum'] as $entity)
		{
			self::assertArrayHasKey($entity, EntityReadPolicy::PERMISSIONS, "$entity has an explicit read policy");
			if (EntityReadPolicy::PERMISSIONS[$entity] === null) continue;
			$api = new GenericEntityApiController(self::$container);
			foreach (['GetObjects', 'GetObject', 'GetUserfields'] as $method)
			{
				$this->expectStatus(fn() => $api->$method(self::request(), new Response(), ['entity' => $entity, 'objectId' => 1]), 403, "$entity/$method denied");
			}
		}
	}

	/**
	 * Proves every FileGroups member in the OpenAPI spec has an explicit read permission, and
	 * that a caller without it is refused for each group and, once granted it, is let through
	 * to the file lookup (404). Groups governed by the owning record, and groups that are
	 * deliberately open, are checked on their own terms.
	 */
	#[Depends('testExposedEntityReadPoliciesRequireGrant')]
	public function testFileGroupReadPolicies(): void
	{
		// Sweep S32: FilesApiController's own fail-closed read-permission table, checked the
		// same way as ExposedEntity/EntityReadPolicy above - every FileGroups enum member has
		// an explicit row, and a group without one is refused rather than served.
		$spec = json_decode(file_get_contents(VICTUAL_ROOT_PATH . '/victual.openapi.json'), true);
		foreach ($spec['components']['schemas']['FileGroups']['enum'] as $group)
		{
			self::assertArrayHasKey($group, FilesApiController::GROUP_READ_PERMISSIONS, "$group has an explicit read policy");
		}

		self::grant([]);
		foreach (FilesApiController::GROUP_READ_PERMISSIONS as $group => $permission)
		{
			$args = ['group' => $group, 'fileName' => base64_encode('nonexistent.png')];
			if ($permission === FilesApiController::OWNER_GOVERNED)
			{
				// #905: no leaf of its own; a name nothing references is an orphan, which only ADMIN reads.
				// The owner rule itself is UserfileOwnerReadTest's.
				$this->expectStatus(fn() => self::$files->ServeFile(self::request(), new Response(), $args), 403, "$group is refused for an unreferenced name");
				self::grant(['ADMIN']);
				$this->expectStatus(fn() => self::$files->ServeFile(self::request(), new Response(), $args), 404, "$group allowed for ADMIN, falls through to the file lookup");
				self::grant([]);
			}
			elseif ($permission === null)
			{
				$this->expectStatus(fn() => self::$files->ServeFile(self::request(), new Response(), $args), 404, "$group is deliberately open and falls through to the file lookup");
			}
			else
			{
				$this->expectStatus(fn() => self::$files->ServeFile(self::request(), new Response(), $args), 403, "$group denied without $permission");
				self::grant([$permission]);
				$this->expectStatus(fn() => self::$files->ServeFile(self::request(), new Response(), $args), 404, "$group allowed with $permission, falls through to the file lookup");
				self::grant([]);
			}
		}

		// The property the finding actually asks for: a group with no row at all, not merely
		// one of the enum's own mapped-but-unpermitted members, is refused rather than served.
		$this->expectStatus(fn() => self::$files->ServeFile(self::request(), new Response(), ['group' => 'unmapped-file-group', 'fileName' => base64_encode('nonexistent.png')]), 400, 'A file group with no row in GROUP_READ_PERMISSIONS is refused, not served');
		$this->expectStatus(fn() => self::$files->DeleteFile(self::request(), new Response(), ['group' => 'unmapped-file-group', 'fileName' => base64_encode('nonexistent.png')]), 400, 'DeleteFile refuses the same unmapped group');
		$this->expectStatus(fn() => self::$files->UploadFile(self::request(), new Response(), ['group' => 'unmapped-file-group', 'fileName' => base64_encode('nonexistent.png')]), 400, 'UploadFile refuses the same unmapped group');
	}

	/**
	 * Proves each view permission (such as STOCK_VIEW or CHORES_VIEW) lets the generic API
	 * list its entity and resolves to no other of the 41 permissions. Since migration 0320 a
	 * view permission is a bundle of plan 42's read leaves (ADR-0057 decision 3), so the rows
	 * below it are catalog leaves only; PermissionCatalogMigrationTest holds which.
	 */
	#[Depends('testFileGroupReadPolicies')]
	public function testGenericLeafPermissionsGrantReadOnly(): void
	{
		$generic = new GenericEntityApiController(self::$container);
		foreach (['STOCK_VIEW' => 'products', 'SHOPPINGLIST_VIEW' => 'shopping_list', 'CHORES_VIEW' => 'chores', 'TASKS_VIEW' => 'tasks', 'RECIPES_VIEW' => 'recipes', 'MEALPLAN_VIEW' => 'meal_plan'] as $permission => $entity)
		{
			self::grant([$permission]);
			$this->expectStatus(fn() => $generic->GetObjects(self::request(), new Response(), ['entity' => $entity]), 200, "$permission allows $entity");
			$resolved = User::ResolvedPermissionNames(9000);
			$catalog = self::$db->query('SELECT name FROM permission_catalog_leaves()')->fetchAll(\PDO::FETCH_COLUMN);
			self::assertSame([$permission], array_values(array_diff($resolved, $catalog)), "$permission confers no other existing permission");
		}
	}

	/**
	 * Proves role assignment and resolution: two assigned roles show up sorted as the
	 * provenance of a resolved permission, the Child role does not confer purchasing or recipe
	 * editing, a direct grant survives role removal, unknown roles and permissions and
	 * malformed bodies are refused with 400, and a built-in role cannot be deleted or have its
	 * code changed but can be renamed.
	 */
	#[Depends('testGenericLeafPermissionsGrantReadOnly')]
	public function testRoleAssignmentAndPermissionResolution(): void
	{
		self::grant(['ADMIN']);
		$assigned = [self::roleId('GUEST'), self::roleId('CHILD')];
		$this->expectStatus(fn() => self::$roleApi->SetUserRoles(self::request('PUT', ['roles' => $assigned]), new Response(), ['userId' => 9001]), 204, 'Assign two roles');
		$response = self::$userApi->ListPermissions(self::request(), new Response(), ['userId' => 9001]);
		$rows = json_decode((string)$response->getBody(), true);
		$stock = array_values(array_filter($rows, fn($r) => $r['permission_name'] === 'STOCK_VIEW'))[0];
		self::assertTrue($stock['has_permission'] === 1 && $stock['via_roles'] === 'CHILD,GUEST', 'Sorted role provenance on resolved endpoint');
		self::assertNotContains('STOCK_PURCHASE', User::ResolvedPermissionNames(9001), 'Child cannot purchase');
		self::assertNotContains('RECIPES', User::ResolvedPermissionNames(9001), 'Child cannot edit recipes');
		self::$db->exec('INSERT INTO user_permissions(user_id, permission_id) VALUES (9001, ' . self::permissionId('STOCK_VIEW') . ')');
		$this->expectStatus(fn() => self::$roleApi->SetUserRoles(self::request('PUT', ['roles' => []]), new Response(), ['userId' => 9001]), 204, 'Remove roles');
		// STOCK_VIEW resolves its plan 42 read leaves too (migration 0320); none of the 41 others.
		$catalog = self::$db->query('SELECT name FROM permission_catalog_leaves()')->fetchAll(\PDO::FETCH_COLUMN);
		self::assertSame(['STOCK_VIEW'], array_values(array_diff(User::ResolvedPermissionNames(9001), $catalog)), 'Overlapping direct grant survives removal');
		$this->expectStatus(fn() => self::$roleApi->SetUserRoles(self::request('PUT', ['roles' => [999999]]), new Response(), ['userId' => 9001]), 400, 'Unknown role refused');
		$this->expectStatus(fn() => self::$roleApi->SetPermissions(self::request('PUT', ['permissions' => [999999]]), new Response(), ['roleId' => self::roleId('CHILD')]), 400, 'Unknown permission refused');
		foreach ([null, ['roles' => '1'], ['roles' => [true]], ['roles' => ['1']], ['roles' => [-1]]] as $body)
			$this->expectStatus(fn() => self::$roleApi->SetUserRoles(self::request('PUT', $body), new Response(), ['userId' => 9001]), 400, 'Malformed roles refused');
		$this->expectStatus(fn() => self::$roleApi->DeleteRole(self::request('DELETE'), new Response(), ['roleId' => self::roleId('CHILD')]), 400, 'Built-in role cannot be deleted');
		$this->expectStatus(fn() => self::$roleApi->EditRole(self::request('PUT', ['name' => 'Kids', 'code' => 'KIDS']), new Response(), ['roleId' => self::roleId('CHILD')]), 400, 'Immutable code');
		$this->expectStatus(fn() => self::$roleApi->EditRole(self::request('PUT', ['name' => 'Kids']), new Response(), ['roleId' => self::roleId('CHILD')]), 204, 'Built-in display name can change');
	}

	/**
	 * Proves callers cannot hand out roles or permissions beyond what they hold: an Adult
	 * cannot assign Admin or widen Child, and a USERS_EDIT holder cannot grant Admin, strip a
	 * stronger user, or grant a permission it lacks. Granting a held direct permission
	 * succeeds.
	 */
	#[Depends('testRoleAssignmentAndPermissionResolution')]
	public function testPrivilegeEscalationRefusedForWeakerGrants(): void
	{
		// Validate the whole proposed grant, not only newly added leaves.
		self::grant([]); self::$db->exec('INSERT INTO user_roles(user_id, role_id) VALUES (9000, ' . self::roleId('ADULT') . ')');
		$this->expectStatus(fn() => self::$roleApi->SetUserRoles(self::request('PUT', ['roles' => [self::roleId('ADMIN')]]), new Response(), ['userId' => 9001]), 403, 'Adult cannot assign Admin');
		$this->expectStatus(fn() => self::$roleApi->SetPermissions(self::request('PUT', ['permissions' => [self::permissionId('MASTER_DATA_EDIT')]]), new Response(), ['roleId' => self::roleId('CHILD')]), 403, 'Adult cannot widen Child');
		self::grant(['USERS_EDIT', 'STOCK_VIEW']);
		$this->expectStatus(fn() => self::$roleApi->SetUserRoles(self::request('PUT', ['roles' => [self::roleId('ADMIN')]]), new Response(), ['userId' => 9001]), 403, 'Delegated editor cannot grant Admin');
		$this->expectStatus(fn() => self::$roleApi->SetUserRoles(self::request('PUT', ['roles' => []]), new Response(), ['userId' => 9002]), 403, 'Cannot strip stronger target');
		$this->expectStatus(fn() => self::$userApi->SetPermissions(self::request('PUT', ['permissions' => [self::permissionId('STOCK_VIEW')]]), new Response(), ['userId' => 9001]), 204, 'USERS_EDIT can grant held direct permission');
		$this->expectStatus(fn() => self::$userApi->SetPermissions(self::request('PUT', ['permissions' => [1]]), new Response(), ['userId' => 9001]), 403, 'Direct grant subset enforced');
	}

	/**
	 * Proves MASTER_DATA_ADD follows the no-escalation rule: a USERS_EDIT caller without it
	 * cannot grant it to a user or role or assign a role carrying it, while holders of
	 * MASTER_DATA_EDIT or ADMIN can.
	 */
	#[Depends('testPrivilegeEscalationRefusedForWeakerGrants')]
	public function testMasterDataAddGrantNeedsTheCallerToHoldIt(): void
	{
		// ADR-0043 decision 1 (issue 742): MASTER_DATA_ADD is an ordinary permission for the
		// no-escalation rule, so a USERS_EDIT account that does not resolve it cannot confer it
		// on a user or on a role, and holders of MASTER_DATA_EDIT or ADMIN can.
		$add = self::permissionId('MASTER_DATA_ADD');
		self::assertGreaterThan(0, $add, 'The MASTER_DATA_ADD row exists');

		self::grant(['USERS_EDIT', 'STOCK_VIEW']);
		self::assertNotContains('MASTER_DATA_ADD', User::ResolvedPermissionNames(9000), 'Precondition: the caller lacks MASTER_DATA_ADD');
		$this->expectStatus(fn() => self::$userApi->SetPermissions(self::request('PUT', ['permissions' => [$add]]), new Response(), ['userId' => 9001]), 403, 'USERS_EDIT without MASTER_DATA_ADD cannot grant it to a user');
		$this->expectStatus(fn() => self::$roleApi->SetPermissions(self::request('PUT', ['permissions' => [$add]]), new Response(), ['roleId' => self::roleId('CHILD')]), 403, 'USERS_EDIT without MASTER_DATA_ADD cannot add it to a role');
		self::assertSame(0, (int)self::$db->query('SELECT COUNT(*) FROM user_permissions WHERE user_id = 9001 AND permission_id = ' . $add)->fetchColumn(), 'The refused user grant wrote nothing');

		// A custom role holding MASTER_DATA_ADD cannot be handed out through SetUserRoles by the same caller.
		self::$db->exec("INSERT INTO roles (code, name, builtin) VALUES ('ADDER', 'Adder', 0)");
		$adder = self::roleId('ADDER');
		try
		{
			self::$db->exec("INSERT INTO role_permissions (role_id, permission_id) VALUES ($adder, $add)");
			$this->expectStatus(fn() => self::$roleApi->SetUserRoles(self::request('PUT', ['roles' => [$adder]]), new Response(), ['userId' => 9001]), 403, 'USERS_EDIT without MASTER_DATA_ADD cannot assign a role that carries it');

			// A caller holding MASTER_DATA_EDIT resolves MASTER_DATA_ADD through the hierarchy.
			self::grant(['USERS_EDIT', 'STOCK_VIEW', 'MASTER_DATA_EDIT']);
			self::assertContains('MASTER_DATA_ADD', User::ResolvedPermissionNames(9000), 'MASTER_DATA_EDIT resolves MASTER_DATA_ADD');
			$this->expectStatus(fn() => self::$userApi->SetPermissions(self::request('PUT', ['permissions' => [$add]]), new Response(), ['userId' => 9001]), 204, 'MASTER_DATA_EDIT holder can grant MASTER_DATA_ADD to a user');
			$this->expectStatus(fn() => self::$roleApi->SetUserRoles(self::request('PUT', ['roles' => [$adder]]), new Response(), ['userId' => 9001]), 204, 'MASTER_DATA_EDIT holder can assign the role that carries it');

			// ADMIN too.
			self::grant(['USERS_EDIT', 'STOCK_VIEW', 'ADMIN']);
			$this->expectStatus(fn() => self::$userApi->SetPermissions(self::request('PUT', ['permissions' => [$add]]), new Response(), ['userId' => 9001]), 204, 'ADMIN can grant MASTER_DATA_ADD to a user');
			$this->expectStatus(fn() => self::$roleApi->SetPermissions(self::request('PUT', ['permissions' => [$add]]), new Response(), ['roleId' => $adder]), 204, 'ADMIN can set MASTER_DATA_ADD on a role');
		}
		finally
		{
			// Restore the state the following tests were written against.
			self::$db->exec("DELETE FROM user_roles WHERE role_id = $adder; DELETE FROM role_permissions WHERE role_id = $adder; DELETE FROM roles WHERE id = $adder; DELETE FROM user_permissions WHERE user_id = 9001");
			self::$db->exec('INSERT INTO user_permissions (user_id, permission_id) VALUES (9001, ' . self::permissionId('STOCK_VIEW') . ')');
		}
	}

	/**
	 * Proves a user whose USERS_EDIT comes only from a role still cannot delete an
	 * administrator's picture, and that a role name containing markup can be created.
	 */
	#[Depends('testMasterDataAddGrantNeedsTheCallerToHoldIt')]
	public function testRoleOnlyEditorInheritsPictureOwnershipRule(): void
	{
		self::grant(['ADMIN']);
		$response = self::$roleApi->CreateRole(self::request('POST', ['code' => 'EDITOR', 'name' => '<img src=x onerror=alert(1)>']), new Response(), []);
		self::$editor = json_decode((string)$response->getBody(), true)['created_object_id'];
		self::$roles->SetPermissions(self::request(), self::$editor, [self::permissionId('USERS_EDIT'), self::permissionId('USERS_EDIT_SELF')]);
		self::grant([]); self::$db->exec('INSERT INTO user_roles(user_id,role_id) VALUES (9000, ' . self::$editor . ')');
		$this->expectStatus(fn() => self::$files->DeleteFile(self::request('DELETE'), new Response(), ['group' => 'userpictures', 'fileName' => base64_encode('protected.png')]), 403, 'Role-only editor cannot delete stronger user picture');
	}

	/**
	 * Runs the own-picture read scenarios in child processes. A caller whose row claims another
	 * user's picture name, or one that two users share, is refused with 403, while a name no
	 * other user claims falls through to a 404 file lookup.
	 */
	#[Depends('testRoleOnlyEditorInheritsPictureOwnershipRule')]
	public function testOwnPictureReadException(): void
	{
		// Issue #177: CheckGroupReadPermission's own-picture exception used to key on
		// VICTUAL_USER_PICTURE_FILE_NAME alone, and USERS_EDIT_SELF (which the Child role
		// holds) lets a caller's own users row claim any name via PUT /api/users/{self} - so
		// a caller who learned rbac-admin's real picture name could set it as their own and
		// read it back with no USERS_READ. Both branches need a caller whose id and claimed
		// picture name are fixed for a whole process, so each runs in its own subprocess.
		self::$db->exec("INSERT INTO users(id, username, password, picture_file_name) VALUES (9003, 'rbac-picture-caller', 'fixture', 'caller-own.png')");
		// picture_file_name carries no uniqueness constraint, so a naive "fetch one matching
		// row and compare its id" is only as safe as fetch()'s row order - undefined once two
		// real users share a filename. This caller is inserted before the user whose picture
		// it does not own, the ordering a plain fetch() is likeliest to return first.
		self::$db->exec("INSERT INTO users(id, username, password, picture_file_name) VALUES (9004, 'rbac-picture-caller-dup', 'fixture', 'shared.png')");
		self::$db->exec("INSERT INTO users(id, username, password, picture_file_name) VALUES (9005, 'rbac-picture-other-dup', 'fixture', 'shared.png')");
		foreach ([
			['9003', 'caller-own.png', '404', 'No other user claims the caller\'s own picture name, so it still falls through to the file lookup'],
			['9003', 'protected.png', '403', 'The caller\'s row claims rbac-admin\'s real picture name, and USERS_READ was never granted - the loosening no longer applies'],
			['9004', 'shared.png', '403', 'A second real user also owns the exact same picture_file_name - the caller\'s own matching row does not excuse the other owner'],
		] as [$callerId, $claimedPictureFileName, $expectedStatus, $message])
		{
			[$exit, $output, $errors] = self::runSubprocess(['OWNPICTURE', $callerId, $claimedPictureFileName, $expectedStatus, $message]);
			self::assertSame(0, $exit, "Own-picture exception ($callerId, $claimedPictureFileName): $output $errors");
		}
	}

	/**
	 * Runs the own-picture delete scenarios in child processes. USERS_EDIT_SELF deletes a
	 * picture only when no other user claims the name, and a USERS_EDIT holder cannot delete a
	 * picture shared with an ADMIN user.
	 */
	#[Depends('testOwnPictureReadException')]
	public function testOwnPictureDeleteException(): void
	{
		// Issue #177's delete-path counterpart: CheckUserPictureDeletion's own-picture early
		// return had exactly the same gap - USERS_EDIT_SELF (Child) is enough to claim
		// rbac-admin's real picture name as one's own and have DeleteFile take it out with no
		// USERS_EDIT/administer check at all.
		self::$db->exec("INSERT INTO users(id, username, password, picture_file_name) VALUES (9006, 'rbac-picture-delete-caller', 'fixture', 'delete-caller-own.png')");
		self::$db->exec('INSERT INTO user_permissions(user_id, permission_id) VALUES (9006, ' . self::permissionId('USERS_EDIT_SELF') . ')');
		foreach ([
			['delete-caller-own.png', '204', 'No other user claims the caller\'s own picture name, so USERS_EDIT_SELF alone deletes it'],
			['protected.png', '403', 'The caller\'s row claims rbac-admin\'s real picture name, and USERS_EDIT was never granted - the loosening no longer applies'],
		] as [$claimedPictureFileName, $expectedStatus, $message])
		{
			[$exit, $output, $errors] = self::runSubprocess(['OWNPICTUREDELETE', '9006', $claimedPictureFileName, $expectedStatus, $message]);
			self::assertSame(0, $exit, "Own-picture deletion exception ($claimedPictureFileName): $output $errors");
		}

		// The administer check must weigh the actual other owner, not an arbitrary row a
		// second unconstrained fetch() happens to return. This caller holds both USERS_EDIT
		// and USERS_EDIT_SELF - strong enough to pass CheckPermission - and genuinely shares
		// one filename with an ADMIN user it cannot administer.
		self::$db->exec("INSERT INTO users(id, username, password, picture_file_name) VALUES (9007, 'rbac-picture-delete-caller-strong', 'fixture', 'strongshared.png')");
		self::$db->exec('INSERT INTO user_permissions(user_id, permission_id) VALUES (9007, ' . self::permissionId('USERS_EDIT') . '), (9007, ' . self::permissionId('USERS_EDIT_SELF') . ')');
		self::$db->exec("INSERT INTO users(id, username, password, picture_file_name) VALUES (9008, 'rbac-picture-delete-target-strong', 'fixture', 'strongshared.png')");
		self::$db->exec('INSERT INTO user_roles(user_id, role_id) VALUES (9008, ' . self::roleId('ADMIN') . ')');
		[$exit, $output, $errors] = self::runSubprocess(['OWNPICTUREDELETE', '9007', 'strongshared.png', '403', 'USERS_EDIT does not excuse administering an ADMIN who shares the filename']);
		self::assertSame(0, $exit, "Own-picture deletion exception (strongshared.png, stronger duplicate owner): $output $errors");
	}

	/**
	 * Proves that when a trigger makes one insert fail partway through replacing a role's
	 * permissions, the role keeps its previous permissions.
	 */
	#[Depends('testOwnPictureDeleteException')]
	public function testFailedPermissionReplacementRollsBack(): void
	{
		self::grant(['ADMIN']);
		$before = self::$roles->GetPermissionIds(self::$editor);
		self::MigratorPdo()->exec("CREATE FUNCTION rbac_fail_grant() RETURNS trigger LANGUAGE plpgsql AS \$\$ BEGIN IF NEW.permission_id = " . self::permissionId('STOCK_VIEW') . " THEN RAISE EXCEPTION 'injected'; END IF; RETURN NEW; END \$\$;
CREATE TRIGGER rbac_fail_grant BEFORE INSERT ON role_permissions FOR EACH ROW EXECUTE FUNCTION rbac_fail_grant()");
		$this->expectStatus(fn() => self::$roleApi->SetPermissions(self::request('PUT', ['permissions' => [self::permissionId('USERS_READ'), self::permissionId('STOCK_VIEW')]]), new Response(), ['roleId' => self::$editor]), 400, 'Injected failure reported');
		self::assertSame($before, self::$roles->GetPermissionIds(self::$editor), 'Permission replacement rolled back');
		self::MigratorPdo()->exec('DROP TRIGGER rbac_fail_grant ON role_permissions; DROP FUNCTION rbac_fail_grant()');
		$new = UsersService::GetInstance()->CreateUser('rbac-new', null, null, 'fixture password');
		self::$newUserId = (int)$new->id;
		// Since ADR-0057 piece 2 a new user holds the self-service definition reads, which every
		// account holds, and nothing an upgrade backfill grants.
		self::assertSame([], array_values(array_diff(User::ResolvedPermissionNames(self::$newUserId), UsersService::SELF_SERVICE_PERMISSIONS)), 'New user does not receive upgrade backfill');
	}

	/**
	 * Proves the roles seed can run twice in a transaction, backfills a previously unprivileged
	 * user with six permissions and keeps a renamed built-in role's name; the transaction is
	 * rolled back.
	 */
	#[Depends('testFailedPermissionReplacementRollsBack')]
	public function testSeedIsIdempotentAndPreservesRenamedBuiltins(): void
	{
		// The same seed used by the migration/importer backfills a pre-existing empty user,
		// is idempotent, and preserves the household's edited role display names.
		self::$db->beginTransaction();
		$seed = file_get_contents(VICTUAL_ROOT_PATH . '/db/pgsql/roles-seed.sql');
		self::$db->exec($seed);
		self::$db->exec($seed);
		// The six view permissions, which since migration 0320 also resolve their plan 42 read leaves.
		$catalog = self::$db->query('SELECT name FROM permission_catalog_leaves()')->fetchAll(\PDO::FETCH_COLUMN);
		self::assertCount(6, array_diff(User::ResolvedPermissionNames(self::$newUserId), $catalog), 'Upgrade backfills a previously unprivileged user');
		self::assertSame('Kids', self::$roles->RequireRole(self::roleId('CHILD'))->name, 'Reseeding preserves renamed built-in');
		self::$db->rollBack();
	}

	/**
	 * Proves the role and user pages (roles list, role edit form, permission list, users list)
	 * render with status 200 and escape a role name containing HTML.
	 */
	#[Depends('testSeedIsIdempotentAndPreservesRenamedBuiltins')]
	public function testRoleUiRendersAndEscapesNames(): void
	{
		$controller = new UsersController(self::$container);
		foreach (['RolesList' => [], 'RoleEditForm' => ['roleId' => self::$editor], 'PermissionList' => ['userId' => 9001], 'UsersList' => []] as $method => $args)
		{
			$response = $controller->$method(self::request(), new Response(), $args);
			$html = (string)$response->getBody();
			self::assertTrue($response->getStatusCode() === 200 && strlen($html) > 100, "$method renders");
			self::assertStringNotContainsString('<img src=x onerror=alert(1)>', $html, "$method escapes role names");
		}
	}

	/**
	 * Runs the helper with VICTUAL_DEFAULT_ROLES set to CHILD in a child process and requires
	 * exit code 0.
	 */
	#[Depends('testRoleUiRendersAndEscapesNames')]
	public function testDefaultRoleChild(): void
	{
		[$exit, $output, $errors] = self::runSubprocess(['CHILD']);
		self::assertSame(0, $exit, "Default roles CHILD: $output $errors");
	}

	/**
	 * Runs the helper with VICTUAL_DEFAULT_ROLES set to ADMIN in a child process and requires
	 * exit code 0.
	 */
	#[Depends('testDefaultRoleChild')]
	public function testDefaultRoleAdmin(): void
	{
		[$exit, $output, $errors] = self::runSubprocess(['ADMIN']);
		self::assertSame(0, $exit, "Default roles ADMIN: $output $errors");
	}

	/**
	 * Runs the helper with VICTUAL_DEFAULT_ROLES set to the unknown code UNKNOWN in a child
	 * process and requires exit code 0.
	 */
	#[Depends('testDefaultRoleAdmin')]
	public function testDefaultRoleUnknown(): void
	{
		[$exit, $output, $errors] = self::runSubprocess(['UNKNOWN']);
		self::assertSame(0, $exit, "Default roles UNKNOWN: $output $errors");
	}
	#[Depends('testSeedFixtureUsers')]
	public function testAccountAndRoleReadsDoNotOpenEachOther(): void
	{
		$roles = fn () => self::$roleApi->ListRoles(self::request(), new Response(), []);
		$users = fn () => self::$userApi->GetUsers(self::request(), new Response(), []);
		$grants = fn () => self::$userApi->ListPermissions(self::request(), new Response(), ['userId' => 9000]);
		$assigned = fn () => self::$roleApi->ListUserRoles(self::request(), new Response(), ['userId' => 9000]);
		self::grant(['USER_ACCOUNTS_READ']);
		$this->expectStatus($users, 200, 'Account reader');
		$this->expectStatus($roles, 403, 'No role list');
		$this->expectStatus($grants, 403, 'No effective grants');
		self::grant(['ROLES_READ']);
		$this->expectStatus($roles, 200, 'Role reader');
		$this->expectStatus($users, 403, 'No account list');
		$this->expectStatus($assigned, 403, 'No assignments');
		self::grant(['ROLES_READ', 'USER_ROLES_READ']);
		$this->expectStatus($assigned, 200, 'Assignment reader');
		self::grant(['USER_PERMISSIONS_READ', 'PERMISSIONS_READ', 'ROLES_READ', 'USER_ROLES_READ']);
		$this->expectStatus($grants, 403, 'No inherited role grants');
		self::grant(['USER_PERMISSIONS_READ', 'PERMISSIONS_READ', 'ROLES_READ', 'USER_ROLES_READ', 'ROLE_PERMISSIONS_READ']);
		$this->expectStatus($grants, 200, 'Effective grants and their role sources');
	}

	#[Depends('testSeedFixtureUsers')]
	public function testDelegatedRoleWritesAreIndependentAndStillBoundBySubset(): void
	{
		$create = fn () => self::$roleApi->CreateRole(self::request('POST', ['name' => 'Leaf role', 'code' => 'LEAF_ROLE']), new Response(), []);
		self::grant(['ROLES_CREATE']);
		$result = $this->expectStatus($create, 200, 'Create without user editing');
		$id = json_decode((string)$result->getBody(), true)['created_object_id'];
		$edit = fn () => self::$roleApi->EditRole(self::request('PUT', ['name' => 'Changed']), new Response(), ['roleId' => $id]);
		$delete = fn () => self::$roleApi->DeleteRole(self::request('DELETE'), new Response(), ['roleId' => $id]);
		$preview = fn () => self::$roleApi->PreviewDelete(self::request('POST'), new Response(), ['roleId' => $id]);
		$set = fn (array $ids) => self::$roleApi->SetPermissions(self::request('PUT', ['permissions' => $ids]), new Response(), ['roleId' => $id]);
		$this->expectStatus($edit, 403, 'Create does not edit');
		self::grant(['ROLES_UPDATE']);
		$this->expectStatus($edit, 204, 'Edit role details');
		$this->expectStatus(fn () => $set([]), 403, 'Editing does not replace role grants');
		$this->expectStatus($delete, 403, 'Editing does not delete');
		self::grant(['ROLE_PERMISSIONS_UPDATE', 'PRODUCTS_READ']);
		$this->expectStatus(fn () => $set([self::permissionId('ADMIN')]), 403, 'Cannot confer a stronger permission');
		$this->expectStatus(fn () => $set([self::permissionId('PRODUCTS_READ')]), 204, 'Grant a held permission');
		$reads = ['ROLE_PERMISSIONS_READ', 'ROLES_READ', 'USER_ACCOUNTS_READ', 'PERMISSIONS_READ'];
		self::grant([...$reads, 'ROLE_PERMISSIONS_UPDATE', 'PRODUCTS_READ']);
		$this->expectStatus($preview, 403, 'Editing grants does not permit a deletion preview');
		self::grant([...$reads, 'ROLES_DELETE']);
		$this->expectStatus($preview, 403, 'Cannot preview deleting a stronger role');
		$controller = new UsersController(self::$container);
		$list = fn () => (string)$controller->RolesList(self::request(), new Response(), [])->getBody();
		self::grant(['ROLES_READ', 'ROLES_DELETE', 'PRODUCTS_READ']);
		$this->expectStatus($preview, 403, 'Deletion alone cannot reveal affected accounts');
		self::assertStringNotContainsString('role-delete-button', $list());
		self::grant([...$reads, 'ROLES_DELETE', 'PRODUCTS_READ']);
		$this->expectStatus($preview, 200, 'Deletion preview does not require editing grants');
		self::assertStringContainsString('role-delete-button', $list());
		self::grant(['ROLES_DELETE']);
		$this->expectStatus($delete, 403, 'Cannot manage a stronger role');
		self::grant(['ROLES_DELETE', 'PRODUCTS_READ']);
		$this->expectStatus($delete, 204, 'Delete manageable role');
	}

	#[Depends('testSeedFixtureUsers')]
	public function testDirectGrantsAndAssignmentsKeepTheirOwnWriteChecks(): void
	{
		$target = ['userId' => 9000];
		$direct = fn () => self::$userApi->SetPermissions(self::request('PUT', ['permissions' => [self::permissionId('ADMIN')]]), new Response(), $target);
		$assign = fn (int $userId) => self::$roleApi->SetUserRoles(self::request('PUT', ['roles' => []]), new Response(), ['userId' => $userId]);
		self::grant(['USER_PERMISSIONS_UPDATE']);
		$this->expectStatus($direct, 403, 'Cannot add ADMIN to oneself');
		$this->expectStatus(fn () => $assign(9000), 403, 'Cannot assign roles with direct grant update');
		self::grant(['USER_ROLES_UPDATE']);
		$this->expectStatus(fn () => $assign(9002), 403, 'Cannot strip a stronger target');
		$this->expectStatus(fn () => $assign(9000), 204, 'Can set own assignments within the subset');
		self::grant(['USER_PERMISSIONS_UPDATE']);
		$this->expectStatus(fn () => self::$userApi->SetPermissions(self::request('PUT', ['permissions' => []]), new Response(), $target), 204, 'Can clear own direct grants');
	}

}
