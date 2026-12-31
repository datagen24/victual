<?php

namespace Victual\Tests\Pgsql;

use FilesystemIterator;
use PDO;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Victual\Controllers\Users\PermissionMissingException;
use Victual\Controllers\Users\User;
use Victual\Services\ConsumptionException;
use Victual\Services\ConsumptionMappingService;
use Victual\Services\ConsumptionRecipeService;
use Victual\Services\RolesService;
use Victual\Tests\Support\PgsqlSchemaTestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * The credential ceiling in Victual\Controllers\Users\User (plan 47 piece 1, shared with plan
 * 37): what a request may do is the user's resolved permissions intersected with what its
 * credential was limited to (ADR-0044 decisions 2 and 3, ADR-0055 decision 5).
 *
 * Nothing in the application sets a ceiling yet, so these tests set one the way a scoped key
 * or a token will.
 */
class CredentialCeilingTest extends PgsqlSchemaTestCase
{
	private const CALLER = 9000;
	private const OTHER = 9501;

	private static PDO $db;

	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();

		self::$db = self::Pdo();
		self::$db->exec("INSERT INTO users (id, username, password) VALUES
			(" . self::CALLER . ", 'ceiling-caller', 'fixture'), (" . self::OTHER . ", 'ceiling-other', 'fixture')");
	}

	protected function setUp(): void
	{
		User::ResetCredentialCeilingForTest();
		self::$db->exec('DELETE FROM user_permissions WHERE user_id IN (' . self::CALLER . ', ' . self::OTHER . ')');
	}

	protected function tearDown(): void
	{
		User::ResetCredentialCeilingForTest();
	}

	private static function Grant(int $userId, string ...$permissions): void
	{
		$grant = self::$db->prepare('INSERT INTO user_permissions (user_id, permission_id) SELECT ?, id FROM permission_hierarchy WHERE name = ?');
		foreach ($permissions as $permission)
		{
			$grant->execute([$userId, $permission]);
			self::assertSame(1, $grant->rowCount(), "$permission is a permission");
		}
	}

	private static function PermissionId(string $name): int
	{
		$statement = self::$db->prepare('SELECT id FROM permission_hierarchy WHERE name = ?');
		$statement->execute([$name]);
		return (int)$statement->fetchColumn();
	}

	/** @return array<string, int> has_permission by name, as the templates receive it */
	private static function TemplateRows(): array
	{
		$rows = json_decode(json_encode(User::PermissionList()), true);
		return array_map(intval(...), array_column($rows, 'has_permission', 'permission_name'));
	}

	private static function Request(): \Psr\Http\Message\ServerRequestInterface
	{
		return (new ServerRequestFactory())->createServerRequest('POST', 'http://localhost/api/users');
	}

	/** Without a ceiling, a credential carries every right of its user, as before. */
	public function testACredentialWithoutACeilingCarriesItsUsersRights(): void
	{
		self::Grant(self::CALLER, 'ADMIN');

		$all = self::$db->query('SELECT name FROM permission_hierarchy')->fetchAll(PDO::FETCH_COLUMN);
		self::assertEqualsCanonicalizing($all, User::ResolvedPermissionNames(self::CALLER));
		self::assertTrue(User::HasPermissions(User::PERMISSION_ADMIN, User::PERMISSION_STOCK_OPEN));
		self::assertNotContains(0, self::TemplateRows());
	}

	/** An ADMIN's credential limited to one leaf holds that leaf and not ADMIN. */
	public function testTheCeilingNarrowsEveryAnswerAboutTheActingUser(): void
	{
		self::Grant(self::CALLER, 'ADMIN');
		User::LimitCredentialTo([User::PERMISSION_STOCK_OPEN]);

		self::assertSame([User::PERMISSION_STOCK_OPEN], User::ResolvedPermissionNames(self::CALLER));
		self::assertTrue(User::HasPermissions(User::PERMISSION_STOCK_OPEN));
		self::assertFalse(User::HasPermissions(User::PERMISSION_STOCK_PURCHASE));
		self::assertFalse(User::HasPermissions(User::PERMISSION_ADMIN));
		self::assertTrue(User::UserHasPermission(self::CALLER, User::PERMISSION_STOCK_OPEN));
		self::assertFalse(User::UserHasPermission(self::CALLER, User::PERMISSION_STOCK_VIEW));
		self::assertFalse(User::UserHasPermission(self::CALLER, User::PERMISSION_STOCK_PRICES_VIEW));
		self::assertFalse(User::PricesVisible());

		$rows = self::TemplateRows();
		self::assertSame((int)self::$db->query('SELECT COUNT(*) FROM permission_hierarchy')->fetchColumn(), count($rows));
		self::assertSame([User::PERMISSION_STOCK_OPEN], array_keys($rows, 1, true));

		$this->expectException(PermissionMissingException::class);
		User::CheckPermission(self::Request(), User::PERMISSION_STOCK_PURCHASE);
	}

	/** A listed parent confers its children, as granting it to a user does. */
	public function testAListedParentConfersItsChildren(): void
	{
		self::Grant(self::CALLER, 'ADMIN');
		User::LimitCredentialTo([User::PERMISSION_USERS_CREATE]);

		$expected = User::PermissionNamesGrantedBy([self::PermissionId('USERS_CREATE')]);
		self::assertContains(User::PERMISSION_USERS_EDIT, $expected);
		self::assertEqualsCanonicalizing($expected, User::ResolvedPermissionNames(self::CALLER));
	}

	/** A ceiling grants nothing: what the user lacks, or loses later, the credential lacks. */
	public function testTheCeilingNeverExceedsTheUser(): void
	{
		self::Grant(self::CALLER, 'STOCK_OPEN');
		User::LimitCredentialTo([User::PERMISSION_ADMIN]);
		self::assertSame([User::PERMISSION_STOCK_OPEN], User::ResolvedPermissionNames(self::CALLER));

		self::$db->exec('DELETE FROM user_permissions WHERE user_id = ' . self::CALLER);
		self::assertSame([], User::ResolvedPermissionNames(self::CALLER));
		self::assertFalse(User::HasPermissions(User::PERMISSION_STOCK_OPEN));
	}

	/** Two limits intersect in either order: a token's scopes and its grant's ceiling. */
	public function testASecondLimitOnlyNarrows(): void
	{
		self::Grant(self::CALLER, 'ADMIN');
		$scopes = [User::PERMISSION_STOCK_OPEN, User::PERMISSION_TASKS_VIEW];
		$grant = [User::PERMISSION_STOCK_OPEN, User::PERMISSION_CHORES_VIEW];

		foreach ([[$scopes, $grant], [$grant, $scopes]] as [$first, $second])
		{
			User::ResetCredentialCeilingForTest();
			User::LimitCredentialTo($first);
			User::LimitCredentialTo($second);
			self::assertSame([User::PERMISSION_STOCK_OPEN], User::ResolvedPermissionNames(self::CALLER));
		}

		User::LimitCredentialTo([User::PERMISSION_ADMIN]);
		self::assertSame([User::PERMISSION_STOCK_OPEN], User::ResolvedPermissionNames(self::CALLER));
	}

	/** An empty list and an unknown name both mean no permission, never no limit. */
	public function testAnEmptyOrUnknownListLeavesNothing(): void
	{
		self::Grant(self::CALLER, 'ADMIN');

		foreach ([[], ['NO_SUCH_PERMISSION']] as $names)
		{
			User::ResetCredentialCeilingForTest();
			User::LimitCredentialTo($names);
			self::assertSame([], User::ResolvedPermissionNames(self::CALLER));
			self::assertFalse(User::HasPermissions(User::PERMISSION_ADMIN));
		}
	}

	/**
	 * The ceiling belongs to the credential, not to the user an administration check asks
	 * about. Were the target filtered too, a narrow credential would see an administrator as
	 * holding almost nothing and could administer them.
	 */
	public function testAnotherUsersPermissionsAreNotFiltered(): void
	{
		self::Grant(self::CALLER, 'ADMIN');
		self::Grant(self::OTHER, 'ADMIN');
		self::assertTrue(User::MayAdminister(self::OTHER));

		User::LimitCredentialTo([User::PERMISSION_USERS]);

		self::assertContains(User::PERMISSION_ADMIN, User::ResolvedPermissionNames(self::OTHER));
		self::assertTrue(User::UserHasPermission(self::OTHER, User::PERMISSION_ADMIN));
		self::assertFalse(User::MayAdminister(self::OTHER));

		self::$db->exec('DELETE FROM user_permissions WHERE user_id = ' . self::OTHER);
		self::Grant(self::OTHER, 'USERS_READ');
		self::assertTrue(User::MayAdminister(self::OTHER));
	}

	/** A credential cannot hand out a permission outside its ceiling, directly or by a role. */
	public function testACredentialCannotGrantBeyondItsCeiling(): void
	{
		self::Grant(self::CALLER, 'ADMIN');
		User::LimitCredentialTo([User::PERMISSION_USERS]);
		User::CheckMayGrant(self::Request(), [self::PermissionId('USERS_READ')]);

		$adminRole = (int)self::$db->query("SELECT id FROM roles WHERE code = 'ADMIN'")->fetchColumn();
		foreach ([
			fn() => User::CheckMayGrant(self::Request(), [self::PermissionId('STOCK_OPEN')]),
			fn() => RolesService::GetInstance()->CheckMayAssign(self::Request(), [$adminRole]),
		] as $grant)
		{
			try
			{
				$grant();
				self::fail('A permission outside the ceiling was granted');
			}
			catch (PermissionMissingException $e)
			{
				self::addToAssertionCount(1);
			}
		}
	}

	/**
	 * The consumption services are passed the user they work for, and used to read
	 * user_permissions_resolved themselves, where a ceiling could not reach them.
	 */
	public function testTheConsumptionServicesApplyTheCeiling(): void
	{
		self::Grant(self::CALLER, 'STOCK_VIEW', 'STOCK_CONSUME');
		self::Grant(self::OTHER, 'STOCK_VIEW');
		self::assertSame([], ConsumptionRecipeService::GetInstance()->ListRecipes(self::CALLER));

		User::LimitCredentialTo([User::PERMISSION_STOCK_CONSUME]);

		// The other user's rights are still their own
		self::assertSame([], ConsumptionRecipeService::GetInstance()->ListRecipes(self::OTHER));

		foreach ([
			fn() => ConsumptionRecipeService::GetInstance()->ListRecipes(self::CALLER),
			fn() => ConsumptionMappingService::GetInstance()->Put(self::CALLER, 'test', 'ref', []),
		] as $call)
		{
			try
			{
				$call();
				self::fail('A consumption service ignored the ceiling');
			}
			catch (ConsumptionException $e)
			{
				self::assertSame(403, $e->status);
				self::assertStringContainsString(User::PERMISSION_CONSUMPTION_PRESETS_READ, $e->getMessage());
			}
		}
	}

	/**
	 * No other application code reads the resolved permission views, because a direct reader
	 * ignores the ceiling. The two listed controllers show an administrator the rights of
	 * the user named in the URL, which are not limited by the administrator's credential.
	 */
	public function testNoOtherCodeReadsTheResolvedPermissionViews(): void
	{
		$paths = array_map(fn($name) => VICTUAL_ROOT_PATH . '/' . $name, ['app.php', 'routes.php']);

		foreach (['bin', 'controllers', 'helpers', 'middleware', 'plugins', 'services', 'views'] as $directory)
		{
			$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(VICTUAL_ROOT_PATH . '/' . $directory, FilesystemIterator::SKIP_DOTS));
			foreach ($files as $file)
			{
				// The commands in bin/ have no extension
				if ($file->getExtension() === 'php' || $directory === 'bin')
				{
					$paths[] = $file->getPathname();
				}
			}
		}

		// The relation properties LessQL builds, such as uihelper_user_permissionsList(), count too. PHP
		// method names and unquoted SQL identifiers ignore case.
		$readers = array_map(fn($path) => substr($path, strlen(VICTUAL_ROOT_PATH) + 1),
			array_filter($paths, fn($path) => preg_match('/user_permissions_resolved|uihelper_user_permissions/i', file_get_contents($path)) === 1));

		sort($readers);
		self::assertSame([
			'controllers/Api/UsersApiController.php',
			'controllers/Users/User.php',
			'controllers/UsersController.php',
			'views/components/userpermission_select.blade.php',
		], $readers, 'Ask User::HasPermissions() or User::UserHasPermission() instead');
	}
}
