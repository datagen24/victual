<?php

namespace Victual\Tests\Pgsql;

use PDO;
use Victual\Services\ApiKeyService;
use Victual\Tests\Support\PgsqlSchemaTestCase;
use Victual\Tests\Support\Subprocess;

/**
 * Issue #208: the Victual half of the MCP sidecar's auth seam, through the whole middleware
 * stack in production mode (docs/mcp-interface-spec.md §4.2, and §11.3's matrix).
 *
 *   - An MCP-type key is accepted in the API key header, exactly as a regular key is.
 *   - A read-only key may GET and may not write: anything else is 403, whatever the route.
 *   - VICTUAL-API-KEY-TYPE narrows the header lookup to one type and never widens it, so a
 *     regular key sent by the sidecar (which always says `mcp`) is not recognised.
 *   - GET /api/user/capabilities tells the acting credential what it is and what it holds,
 *     and two keys whose users differ in one permission get answers differing in exactly
 *     that permission.
 *
 * Every request is its own process (tests/Pgsql/request-subprocess-helper.php): the
 * authentication middleware define()s the acting user, and PHP cannot redefine a constant.
 */
class McpAuthTest extends PgsqlSchemaTestCase
{
	private static PDO $db;

	/** @var array<string,string> plaintext keys by name */
	private static array $keys = [];

	/**
	 * Creates two users who differ only in RECIPES_VIEW, then a regular key, a read-only MCP key, a
	 * writable MCP key, a read-only MCP key for the second user, a calendar sharing key and a
	 * session.
	 */
	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();

		self::$db = self::Pdo();

		// Two users differing in exactly one permission: both can read stock and the
		// shopping list, only the first can read recipes. Both may edit master data (which
		// the generic POST /api/objects/tasks checks), so a refused write is refused for
		// the key's flag and not for a missing permission.
		self::$db->exec("INSERT INTO users(id, username, password) VALUES (9400, 'mcp-cook', 'fixture'), (9401, 'mcp-shopper', 'fixture')");
		$grant = self::$db->prepare('INSERT INTO user_permissions (user_id, permission_id) SELECT ?, id FROM permission_hierarchy WHERE name = ?');
		// CALENDAR_VIEW (issue #521, #487 remediation, migration 0299) is granted to both -
		// testTwoUsersDifferingInOnePermissionDifferInExactlyThatPermission() depends on
		// RECIPES_VIEW staying the only difference between them - because
		// CalendarApiController::IcalSharingLink() now requires it even for a non-read-only
		// key (testAReadOnlyKeyMayNotCallTheGetRoutesThatWrite() calls it as 'mcp-writable',
		// issued for user 9400, and expects 200, not a permission refusal - the read-only
		// flag is what that test is about, not CALENDAR_VIEW).
		foreach (['STOCK_VIEW', 'SHOPPINGLIST_VIEW', 'RECIPES_VIEW', 'TASKS', 'TASKS_VIEW', 'MASTER_DATA_EDIT', 'CALENDAR_VIEW'] as $permission)
		{
			$grant->execute([9400, $permission]);
		}
		foreach (['STOCK_VIEW', 'SHOPPINGLIST_VIEW', 'TASKS', 'TASKS_VIEW', 'MASTER_DATA_EDIT', 'CALENDAR_VIEW'] as $permission)
		{
			$grant->execute([9401, $permission]);
		}

		self::$keys['regular'] = self::issueKey(9400, ApiKeyService::API_KEY_TYPE_DEFAULT, false);
		self::$keys['mcp-read-only'] = self::issueKey(9400, ApiKeyService::API_KEY_TYPE_MCP, true);
		self::$keys['mcp-writable'] = self::issueKey(9400, ApiKeyService::API_KEY_TYPE_MCP, false);
		self::$keys['mcp-shopper'] = self::issueKey(9401, ApiKeyService::API_KEY_TYPE_MCP, true);

		// A calendar sharing key is stored as issued (ApiKeyService::StoredValueOf)
		self::$keys['calendar'] = 'mcp-auth-test-calendar-key';
		$stmt = self::$db->prepare("INSERT INTO api_keys (api_key, user_id, expires, key_type) VALUES (?, 9400, '2999-12-31 23:59:59', ?)");
		$stmt->execute([self::$keys['calendar'], ApiKeyService::API_KEY_TYPE_SPECIAL_PURPOSE_CALENDAR_ICAL]);

		self::$db->exec("INSERT INTO sessions(session_key, user_id, expires) VALUES ('" . \Victual\Services\SessionService::HashKey('mcp-auth-session') . "', 9400, now() + interval '1 day')");
	}

	/** Inserts a key row the way ApiKeyService::CreateApiKey() stores one, and returns its plaintext. */
	private static function issueKey(int $userId, string $type, bool $readOnly): string
	{
		$plaintext = bin2hex(random_bytes(25));
		$stmt = self::$db->prepare("INSERT INTO api_keys (api_key, key_hint, user_id, expires, key_type, read_only) VALUES (?, ?, ?, now() + interval '30 days', ?, ?)");
		$stmt->execute([ApiKeyService::HashKey($plaintext), substr($plaintext, -4), $userId, $type, $readOnly ? 1 : 0]);

		return $plaintext;
	}

	/** @return array{status: int, body: string} */
	private static function send(string $method, string $path, array $headers = [], ?array $body = null, ?string $cookie = null): array
	{
		$spec = array_filter(['method' => $method, 'path' => $path, 'headers' => $headers, 'body' => $body, 'cookie' => $cookie], fn ($v) => $v !== null);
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

		$result = json_decode((string)$output, true);
		self::assertIsArray($result, "the request helper printed no JSON for $method $path. stdout: $output\nstderr: $errors");

		return $result;
	}

	/** The request headers carrying the named test key, with any extra headers appended. */
	private static function withKey(string $name, array $extra = []): array
	{
		return ['VICTUAL-API-KEY' => self::$keys[$name]] + $extra;
	}

	/** GETs /api/user/capabilities with the named key, asserts 200 and returns the decoded body. */
	private static function capabilities(string $name, array $extra = []): array
	{
		$response = self::send('GET', '/api/user/capabilities', self::withKey($name, $extra));
		self::assertSame(200, $response['status'], $response['body']);

		return json_decode($response['body'], true);
	}

	/** A request with no credential answers 401. */
	public function testNoCredentialIsUnauthorized(): void
	{
		self::assertSame(401, self::send('GET', '/api/user/capabilities')['status']);
	}

	/** Plan 42. The sidecar tests use these same capabilities to exercise tools/list and tools/call. */
	public function testHouseholdRolesThroughMcpKeys(): void
	{
		$matrix = json_decode(file_get_contents(VICTUAL_ROOT_PATH . '/mcp/tests/fixtures/role-tools.json'), true, flags: JSON_THROW_ON_ERROR);
		$all = array_merge(...array_column($matrix, 'permissions'));
		$type = ['VICTUAL-API-KEY-TYPE' => ApiKeyService::API_KEY_TYPE_MCP];
		$user = self::$db->prepare("INSERT INTO users (id, username, password) VALUES (?, ?, 'fixture')");
		$assign = self::$db->prepare('INSERT INTO user_roles (user_id, role_id) SELECT ?, id FROM roles WHERE code = ? AND builtin = 1');
		self::$db->exec("INSERT INTO locations (id, name) VALUES (9410, 'MCP shelf')");
		self::$db->exec("INSERT INTO quantity_units (id, name, name_plural) VALUES (9410, 'MCP piece', 'MCP pieces')");
		self::$db->exec("INSERT INTO products (id, name, location_id, qu_id_purchase, qu_id_stock, qu_id_consume, qu_id_price)
			VALUES (9410, 'MCP rice', 9410, 9410, 9410, 9410, 9410)");

		foreach (['ADMIN', 'HOUSEHOLD_MANAGER', 'ADULT', 'CHILD', 'GUEST'] as $index => $role)
		{
			$id = 9410 + $index;
			$user->execute([$id, 'mcp-' . strtolower($role)]);
			$assign->execute([$id, $role]);
			self::assertSame(1, $assign->rowCount(), $role);
			self::$keys[$role] = self::issueKey($id, ApiKeyService::API_KEY_TYPE_MCP, false);
			$headers = self::withKey($role, $type);
			$grants = self::capabilities($role, $type)['permissions'];
			$groups = array_filter($matrix, fn ($group) => in_array($role, $group['roles'], true));
			$expected = array_merge(...array_column($groups, 'permissions'));
			self::assertEqualsCanonicalizing($expected, array_intersect($grants, $all), $role);

			$shop = $role !== 'GUEST';
			$purchase = in_array($role, ['ADMIN', 'HOUSEHOLD_MANAGER', 'ADULT'], true);
			$catalog = in_array($role, ['ADMIN', 'HOUSEHOLD_MANAGER'], true);
			$probe = static function (int $status, string $method, string $path, ?array $body = null) use ($role, $headers): array {
				$response = self::send($method, $path, $headers, $body);
				self::assertSame($status, $response['status'], "$role $method $path " . $response['body']);

				return $response;
			};

			$probe(200, 'GET', '/api/recipes/fulfillment');
			$probe($catalog ? 200 : 403, 'POST', '/api/objects/locations', ['name' => "MCP $role"]);
			$probe($shop ? 200 : 403, 'GET', '/api/objects/shopping_list');
			$shopping = '/api/stock/shoppinglist/add-product';
			$item = ['product_id' => 9410, 'product_amount' => 1, 'list_id' => 1];
			$probe($shop ? 204 : 403, 'POST', $shopping, $item);
			$readOnly = ['VICTUAL-API-KEY' => self::issueKey($id, ApiKeyService::API_KEY_TYPE_MCP, true)] + $type;
			$denied = self::send('POST', $shopping, $readOnly, $item);
			self::assertSame(403, $denied['status'], $role);
			self::assertStringContainsString('read-only', $denied['body'], $role);

			// The first purchase leaves enough stock for every later role to try consuming it.
			$probe($purchase ? 200 : 403, 'POST', '/api/stock/products/9410/add', ['amount' => 10, 'price' => 3]);
			$probe($shop ? 200 : 403, 'POST', '/api/stock/products/9410/consume', ['amount' => 1, 'spoiled' => false]);
			$journal = $probe(200, 'GET', '/api/objects/stock_log');
			$rows = json_decode($journal['body'], true, flags: JSON_THROW_ON_ERROR);
			self::assertNotEmpty($rows, $role);
			foreach ($rows as $row)
			{
				self::assertSame($purchase, array_key_exists('price', $row), $role);
			}
		}
		self::assertSame(26, (int)self::$db->query('SELECT sum(amount) FROM stock WHERE product_id = 9410')->fetchColumn());
		self::assertSame(4, (int)self::$db->query('SELECT sum(amount) FROM shopping_list WHERE product_id = 9410')->fetchColumn());
	}

	/** An MCP key sent in the API key header is accepted on a read route. */
	public function testAnMcpKeyIsAcceptedInTheHeader(): void
	{
		self::assertSame(200, self::send('GET', '/api/stock', self::withKey('mcp-read-only'))['status']);
	}

	/**
	 * A read-only key can GET tasks, but POST, PUT and DELETE are refused with 403 'read-only' and
	 * the refused write leaves no row.
	 */
	public function testAReadOnlyKeyMayReadAndMayNotWrite(): void
	{
		self::assertSame(200, self::send('GET', '/api/tasks', self::withKey('mcp-read-only'))['status']);

		$post = self::send('POST', '/api/objects/tasks', self::withKey('mcp-read-only'), ['name' => 'Refused']);
		self::assertSame(403, $post['status']);
		self::assertStringContainsString('read-only', $post['body']);

		// The other non-safe methods, on routes the user holds the permission for - the flag
		// decides, not the route or the permission. PUT and DELETE on user settings need no
		// permission at all, so a 403 there can only be the flag. (PATCH has no route in
		// this API: routing answers it 405 before authentication runs.)
		foreach (['PUT', 'DELETE'] as $method)
		{
			self::assertSame(403, self::send($method, '/api/objects/tasks/1', self::withKey('mcp-read-only'), ['name' => 'x'])['status'], "$method on a task");
			self::assertSame(403, self::send($method, '/api/user/settings/mcp_auth_test', self::withKey('mcp-read-only'), ['value' => 'x'])['status'], "$method on a user setting");
		}

		$written = (int)self::$db->query("SELECT count(*) FROM tasks WHERE name = 'Refused'")->fetchColumn();
		self::assertSame(0, $written, 'the refused write left nothing behind');
	}

	/**
	 * A read-only key is refused 403 on the GET routes that have side effects (calendar sharing
	 * link, external barcode lookup, thermal print) and creates no calendar key, while a writable
	 * key may call the sharing link.
	 */
	public function testAReadOnlyKeyMayNotCallTheGetRoutesThatWrite(): void
	{
		$sharingLink = self::send('GET', '/api/calendar/ical/sharing-link', self::withKey('mcp-read-only'));
		self::assertSame(403, $sharingLink['status'], 'the sharing link creates a calendar key on first use');
		self::assertSame(403, self::send('GET', '/api/stock/barcodes/external-lookup/4006381333931?add=true', self::withKey('mcp-read-only'))['status'], 'the external lookup can create a product');
		self::assertSame(403, self::send('GET', '/api/print/shoppinglist/thermal', self::withKey('mcp-read-only'))['status'], 'the thermal print drives a printer');

		$created = (int)self::$db->query("SELECT count(*) FROM api_keys WHERE user_id = 9400 AND key_type = 'special-purpose-calendar-ical' AND api_key <> 'mcp-auth-test-calendar-key'")->fetchColumn();
		self::assertSame(0, $created, 'no calendar key was created behind the refusal');

		self::assertSame(200, self::send('GET', '/api/calendar/ical/sharing-link', self::withKey('mcp-writable'))['status'], 'a key that is not read-only still may');
	}

	/** A writable MCP key can create a task. */
	public function testAWritableMcpKeyMayWrite(): void
	{
		$post = self::send('POST', '/api/objects/tasks', self::withKey('mcp-writable'), ['name' => 'Written by a writable MCP key']);
		self::assertSame(200, $post['status'], $post['body']);
	}

	/**
	 * The key-type header restricts which key types are accepted: it rejects mismatched, unknown
	 * and special-purpose types, and a calendar key is not accepted without it.
	 */
	public function testTheExpectedTypeHeaderNarrowsAndNeverWidens(): void
	{
		$mcp = ['VICTUAL-API-KEY-TYPE' => ApiKeyService::API_KEY_TYPE_MCP];

		self::assertSame(200, self::send('GET', '/api/stock', self::withKey('mcp-read-only', $mcp))['status'], 'an MCP key passes when MCP is expected');
		self::assertSame(401, self::send('GET', '/api/stock', self::withKey('regular', $mcp))['status'], 'a regular key does not pass when MCP is expected - the sidecar path is MCP-only');
		self::assertSame(200, self::send('GET', '/api/stock', self::withKey('regular', ['VICTUAL-API-KEY-TYPE' => 'default']))['status'], 'a regular key passes when a regular key is expected');
		self::assertSame(401, self::send('GET', '/api/stock', self::withKey('regular', ['VICTUAL-API-KEY-TYPE' => 'no-such-type']))['status'], 'an unknown type matches nothing');
		self::assertSame(401, self::send('GET', '/api/stock', self::withKey('calendar', ['VICTUAL-API-KEY-TYPE' => ApiKeyService::API_KEY_TYPE_SPECIAL_PURPOSE_CALENDAR_ICAL]))['status'],
			'the header cannot be used to reach a special-purpose key type');
		self::assertSame(401, self::send('GET', '/api/stock', self::withKey('calendar'))['status'], 'nor is a calendar key accepted in the header without it');
	}

	/** The capabilities answer reports the key's type, read-only flag and a sorted permission list. */
	public function testCapabilitiesDescribeTheActingKey(): void
	{
		$readOnly = self::capabilities('mcp-read-only');
		self::assertSame('mcp', $readOnly['key_type']);
		self::assertTrue($readOnly['read_only']);
		self::assertFalse($readOnly['scoped']);
		self::assertContains('RECIPES_VIEW', $readOnly['permissions']);

		$regular = self::capabilities('regular');
		self::assertSame('default', $regular['key_type']);
		self::assertFalse($regular['read_only']);
		self::assertFalse($regular['scoped']);

		$sorted = $readOnly['permissions'];
		sort($sorted);
		self::assertSame($sorted, $readOnly['permissions'], 'permissions are sorted');
	}

	/** For a session login the capabilities answer has a null key type and read_only false. */
	public function testCapabilitiesForASessionHaveNoKeyType(): void
	{
		$response = self::send('GET', '/api/user/capabilities', [], null, 'mcp-auth-session');
		self::assertSame(200, $response['status'], $response['body']);
		$capabilities = json_decode($response['body'], true);

		self::assertNull($capabilities['key_type']);
		self::assertFalse($capabilities['read_only']);
		self::assertFalse($capabilities['scoped']);
	}

	/**
	 * The capabilities of the two fixture users differ in exactly RECIPES_VIEW and what it
	 * resolves to: since migration 0320 a grant holds its catalog descendants through
	 * permission_tree (RECIPES_READ, RECIPE_PICTURES_READ, ...), so the expected difference
	 * is read from the tree rather than listed here.
	 */
	public function testTwoUsersDifferingInOnePermissionDifferInExactlyThatPermission(): void
	{
		$cook = self::capabilities('mcp-read-only')['permissions'];
		$shopper = self::capabilities('mcp-shopper')['permissions'];

		$expected = self::$db->query(
			"SELECT name FROM permission_tree WHERE id = (SELECT id FROM permission_hierarchy WHERE name = 'RECIPES_VIEW')
			EXCEPT
			SELECT pt.name FROM user_permissions up JOIN permission_tree pt ON pt.id = up.permission_id WHERE up.user_id = 9401
			ORDER BY 1"
		)->fetchAll(PDO::FETCH_COLUMN);
		self::assertContains('RECIPES_VIEW', $expected);
		// Sorted in PHP like $difference: ORDER BY follows the database's collation.
		sort($expected);

		$difference = array_values(array_diff($cook, $shopper));
		sort($difference);
		self::assertSame($expected, $difference);
		self::assertSame([], array_values(array_diff($shopper, $cook)));
	}
}
