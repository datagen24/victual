<?php

namespace Victual\Tests\Pgsql;

use PDO;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Victual\Controllers\Api\UsersApiController;
use Victual\Controllers\Users\User;
use Victual\Services\UsersService;
use Victual\Tests\Support\PgsqlSchemaTestCase;

/**
 * Issue 1111, ADR-0057 piece 2 (plan 42, "Later pieces"): every new human holds the self-service
 * reads USERFIELDS_READ and USERENTITIES_READ, so piece 3's definition-read checks refuse nobody
 * who could read before (plan 42 answer 4).
 *
 * The mechanism is a direct user_permissions grant, the same row migration 0320 wrote for every
 * user that existed then. UsersService::CreateUser() grants these reads to humans.
 * CreateAgent() grants neither. This class tests a fresh install's bootstrap
 * administrator, UsersService::CreateUser(), POST /api/users, and a user written outside both.
 * Paths that need another process or phase are tested where those already run:
 * VICTUAL_DEFAULT_ROLES in rbac-subprocess-helper.php (RbacTest), the reverse proxy in
 * AuthStackTest, the demo data in DemoDataTest and the legacy importer in
 * .devtools/pgsql/import-tests.php. testEveryUserCreationSiteIsKnown() fails when a new place
 * starts writing users, so that a new path cannot skip the grant unnoticed.
 */
class SelfServicePermissionsTest extends PgsqlSchemaTestCase
{
	/**
	 * Every statement in application code that writes a users row, by file. Each file is a path
	 * this class or another test named in the class docblock covers.
	 */
	private const USER_CREATION_SITES = [
		// CreateUser(): POST /api/users, the reverse proxy backend, VICTUAL_DEFAULT_PERMISSIONS/_ROLES.
		// CreateAgent(): independent agents receive no implicit human grants.
		'services/UsersService.php' => 2,
		// SeedAdminUser(): the bootstrap administrator, before migration 0320 grants every user.
		'services/Database/InitialDataSeeder.php' => 1,
		// The demo users, followed by GrantSelfServicePermissions().
		'services/DemoDataGeneratorService.php' => 3,
	];

	private static PDO $db;

	/**
	 * Migrates the class's database and adds the caller, user 9000, that POST /api/users runs as.
	 */
	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();
		self::$db = self::Pdo();
		self::$db->exec("INSERT INTO users (id, username, password) VALUES (9000, 'phpunit-caller', 'fixture')");
	}

	/**
	 * The names user $userId is granted directly, sorted.
	 *
	 * @return list<string>
	 */
	private static function DirectGrants(int $userId): array
	{
		$statement = self::$db->prepare('SELECT p.name FROM user_permissions up JOIN permission_hierarchy p ON p.id = up.permission_id WHERE up.user_id = ? ORDER BY p.name');
		$statement->execute([$userId]);
		return $statement->fetchAll(PDO::FETCH_COLUMN);
	}

	/**
	 * The id of the user with the given name.
	 */
	private static function UserId(string $username): int
	{
		$statement = self::$db->prepare('SELECT id FROM users WHERE username = ?');
		$statement->execute([$username]);
		return (int)$statement->fetchColumn();
	}

	/**
	 * Proves the set is the two definition reads, both rows of the migrated tree.
	 */
	public function testTheSetIsTheTwoDefinitionReads(): void
	{
		self::assertSame([User::PERMISSION_USERFIELDS_READ, User::PERMISSION_USERENTITIES_READ], UsersService::SELF_SERVICE_PERMISSIONS);
		self::assertCount(2, UsersService::GetInstance()->GetSelfServicePermissionIds(), 'Both names are rows of permission_hierarchy');
	}

	/**
	 * Proves a fresh install's bootstrap administrator holds both reads as direct grants. The
	 * seeder creates the account before migration 0320, which grants every user that exists.
	 */
	public function testTheBootstrapAdministratorIsGrantedBothReads(): void
	{
		$adminId = self::UserId('admin');
		self::assertGreaterThan(0, $adminId, 'The bootstrap administrator exists');
		self::assertSame([], array_values(array_diff(UsersService::SELF_SERVICE_PERMISSIONS, self::DirectGrants($adminId))), 'The bootstrap administrator holds both reads directly');
	}

	public function testIndependentAgentsStartWithoutHumanSelfServiceGrants(): void
	{
		UsersService::GetInstance()->CreateAgent('independent-agent', null, null, self::UserId('admin'), null);
		$id = self::UserId('independent-agent');
		self::assertGreaterThan(0, $id);
		self::assertSame([], self::DirectGrants($id));
	}

	/**
	 * Proves UsersService::CreateUser() with the shipped, empty VICTUAL_DEFAULT_PERMISSIONS and
	 * VICTUAL_DEFAULT_ROLES grants exactly the two reads and resolves nothing else.
	 */
	public function testCreateUserGrantsBothReadsAndNothingElse(): void
	{
		self::assertSame([], VICTUAL_DEFAULT_PERMISSIONS, 'Precondition: the shipped default permissions are empty');
		self::assertSame([], VICTUAL_DEFAULT_ROLES, 'Precondition: the shipped default roles are empty');

		$user = UsersService::GetInstance()->CreateUser('self-service-service', null, null, 'fixture');

		self::assertSame(['USERENTITIES_READ', 'USERFIELDS_READ'], self::DirectGrants((int)$user->id));
		$resolved = User::ResolvedPermissionNames((int)$user->id);
		sort($resolved);
		self::assertSame(['USERENTITIES_READ', 'USERFIELDS_READ'], $resolved, 'The two reads are leaves and confer nothing else');
	}

	/**
	 * Proves POST /api/users grants both reads, and that the creator need not hold them: a
	 * caller with USERS_CREATE alone, its own reads revoked, still creates the account. The
	 * reads are what every account receives, not a grant the creator chooses, so
	 * User::CheckMayGrant() does not bound them.
	 */
	public function testPostUsersGrantsBothReadsWhateverTheCreatorHolds(): void
	{
		self::$db->exec("DELETE FROM user_permissions WHERE user_id = 9000; INSERT INTO user_permissions (user_id, permission_id) SELECT 9000, id FROM permission_hierarchy WHERE name = 'USERS_CREATE'");
		self::assertNotContains('USERFIELDS_READ', User::ResolvedPermissionNames(9000), 'Precondition: the creator lacks the reads');

		$container = new \DI\Container();
		$container->set('view', new \Victual\Helpers\SlimBladeView(VICTUAL_ROOT_PATH . '/views', VICTUAL_DATAPATH));
		$container->set('UrlManager', new \Victual\Helpers\UrlManager(''));
		$request = (new ServerRequestFactory())->createServerRequest('POST', 'http://localhost/api/users')
			->withHeader('Content-Type', 'application/json')
			->withParsedBody(['username' => 'self-service-api', 'password' => 'fixture']);
		$response = (new UsersApiController($container))->CreateUser($request, new Response(), []);

		self::assertSame(204, $response->getStatusCode(), (string)$response->getBody());
		self::assertSame(['USERENTITIES_READ', 'USERFIELDS_READ'], self::DirectGrants(self::UserId('self-service-api')));
	}

	/**
	 * Proves GrantSelfServicePermissions() grants both reads to a user written outside
	 * CreateUser(), and that a second call, or a user already holding one, adds no duplicate.
	 */
	public function testGrantSelfServicePermissionsIsIdempotent(): void
	{
		self::$db->exec("INSERT INTO users (id, username, password) VALUES (9100, 'self-service-sql', 'fixture')");
		self::$db->exec("INSERT INTO user_permissions (user_id, permission_id) SELECT 9100, id FROM permission_hierarchy WHERE name = 'USERFIELDS_READ'");

		UsersService::GetInstance()->GrantSelfServicePermissions(9100);
		UsersService::GetInstance()->GrantSelfServicePermissions(9100);

		self::assertSame(['USERENTITIES_READ', 'USERFIELDS_READ'], self::DirectGrants(9100));
	}

	/**
	 * Proves the statements that write a users row in application code are the ones
	 * USER_CREATION_SITES lists, so a new creation path fails here until it is covered.
	 * Comments do not count; bin/ scripts are read as PHP.
	 */
	public function testEveryUserCreationSiteIsKnown(): void
	{
		$pattern = '/users\(\)\s*->\s*(?:createRow|insert)\s*\(|INSERT\s+INTO\s+"?users"?\s*[(\s]|->Insert\(\s*\'users\'/i';
		$found = [];

		$files = [];
		foreach (['controllers', 'services', 'middleware', 'helpers'] as $root)
		{
			$iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(VICTUAL_ROOT_PATH . '/' . $root, \FilesystemIterator::SKIP_DOTS));
			foreach ($iterator as $file)
			{
				if ($file->isFile() && str_ends_with($file->getFilename(), '.php'))
				{
					$files[] = $file->getPathname();
				}
			}
		}
		foreach (glob(VICTUAL_ROOT_PATH . '/bin/*') as $script)
		{
			$files[] = $script;
		}

		foreach ($files as $path)
		{
			$code = '';
			foreach (token_get_all(file_get_contents($path)) as $token)
			{
				if (!is_array($token) || !in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true))
				{
					$code .= is_array($token) ? $token[1] : $token;
				}
			}

			$count = preg_match_all($pattern, $code);
			if ($count > 0)
			{
				$found[substr($path, strlen(VICTUAL_ROOT_PATH) + 1)] = $count;
			}
		}

		ksort($found);
		$expected = self::USER_CREATION_SITES;
		ksort($expected);
		self::assertSame($expected, $found, 'A new statement writes users rows. Grant SELF_SERVICE_PERMISSIONS only to humans, test the new path and list it here.');
	}
}
