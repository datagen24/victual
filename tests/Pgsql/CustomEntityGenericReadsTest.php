<?php

namespace Victual\Tests\Pgsql;

use PDO;
use Victual\Services\ApiKeyService;
use Victual\Tests\Support\PgsqlSchemaTestCase;
use Victual\Tests\Support\Subprocess;

/**
 * Issue #869: the generic read of custom-entity rows was open to any authenticated caller.
 *
 * USEROBJECTS_READ guards both rows and their custom fields. Definition reads need
 * their own grants, which the upgrade and user creation supply (plan 42).
 * The userfiles file group follows the records that reference a file (#905), not
 * MASTER_DATA_EDIT: file and image user fields render through /api/files/userfiles/ on pages
 * that need only STOCK_VIEW or EQUIPMENT_VIEW, which the last test guards against a blunt gate.
 *
 * Every request is its own process (request-subprocess-helper.php): the authentication
 * middleware define()s the acting user, and PHP cannot redefine a constant.
 */
class CustomEntityGenericReadsTest extends PgsqlSchemaTestCase
{
	private static PDO $db;

	/** @var array<string,string> plaintext keys by name */
	private static array $keys = [];

	private const SECRET = 'TOPSECRET869';

	private static int $objectId;
	private static int $entityId;

	/**
	 * Creates five callers (no permission, STOCK_VIEW, MASTER_DATA_EDIT, ADMIN and read leaves) with API keys,
	 * a custom entity with one object, and the user fields and secret value the tests read.
	 */
	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();
		self::$db = self::Pdo();

		self::$db->exec("INSERT INTO users(id, username, password) VALUES (9600, 'ce-zero', 'fixture'), (9601, 'ce-stock-viewer', 'fixture'), (9602, 'ce-master-data', 'fixture'), (9603, 'ce-admin', 'fixture'), (9604, 'ce-reader', 'fixture')");
		$grant = self::$db->prepare('INSERT INTO user_permissions (user_id, permission_id) SELECT ?, id FROM permission_hierarchy WHERE name = ?');
		$grant->execute([9601, 'STOCK_VIEW']);
		$grant->execute([9602, 'MASTER_DATA_EDIT']);
		$grant->execute([9603, 'ADMIN']);
		$grant->execute([9604, 'USEROBJECTS_READ']);
		$grant->execute([9604, 'USERFIELDS_READ']);
		$grant->execute([9604, 'USERENTITIES_READ']);
		foreach ([9604 => 'reader', 9600 => 'zero', 9601 => 'stock', 9602 => 'editor', 9603 => 'admin'] as $userId => $name)
		{
			self::$keys[$name] = self::issueKey($userId);
		}

		self::$entityId = (int)self::$db->query("INSERT INTO userentities(name, caption) VALUES ('ce-garage', 'Garage') RETURNING id")->fetchColumn();
		self::$objectId = (int)self::$db->query('INSERT INTO userobjects(userentity_id) VALUES (' . self::$entityId . ') RETURNING id')->fetchColumn();
		// The app stores a custom entity's fields under 'userentity-<name>', and the values
		// of an object under that entity: the userobjects row itself carries no data.
		self::$db->exec("INSERT INTO userfields(entity, name, caption, type) VALUES ('userentity-ce-garage', 'ce_note', 'Note', 'text-single-line'), ('products', 'ce_manual', 'Manual', 'file')");
		$noteFieldId = (int)self::$db->query("SELECT id FROM userfields WHERE entity = 'userentity-ce-garage' AND name = 'ce_note'")->fetchColumn();
		self::$db->prepare('INSERT INTO userfield_values(field_id, object_id, value) VALUES (?, ?, ?)')->execute([$noteFieldId, (string)self::$objectId, self::SECRET]);
	}

	/** Inserts a 30-day default read-write API key for the user and returns its plaintext. */
	private static function issueKey(int $userId): string
	{
		$plaintext = bin2hex(random_bytes(25));
		$stmt = self::$db->prepare("INSERT INTO api_keys (api_key, key_hint, user_id, expires, key_type, read_only) VALUES (?, ?, ?, now() + interval '30 days', ?, 0)");
		$stmt->execute([ApiKeyService::HashKey($plaintext), substr($plaintext, -4), $userId, ApiKeyService::API_KEY_TYPE_DEFAULT]);

		return $plaintext;
	}

	/** @return array{status: int, body: mixed} */
	private static function send(string $method, string $path, string $apiKey, ?string $rawBody = null): array
	{
		$spec = ['method' => $method, 'path' => $path, 'headers' => ['VICTUAL-API-KEY' => $apiKey]];
		if ($rawBody !== null)
		{
			$spec['rawBody'] = $rawBody;
			$spec['headers']['Content-Type'] = 'application/octet-stream';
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

		$response = json_decode($output, true);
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

	/**
	 * Proves that callers without USEROBJECTS_READ get 403 for both the userobjects list and a
	 * single userobject, with no row data in the body.
	 */
	public function testCallerWithoutReadPermissionCannotReadUserobjects(): void
	{
		foreach (['zero', 'stock'] as $who)
		{
			$list = self::send('GET', '/api/objects/userobjects', self::$keys[$who]);
			self::assertSame(403, $list['status'], "$who: the list is refused");
			self::assertStringNotContainsString('userentity_id', is_string($list['body']) ? $list['body'] : json_encode($list['body']), "$who: and carries no row data");

			$one = self::send('GET', '/api/objects/userobjects/' . self::$objectId, self::$keys[$who]);
			self::assertSame(403, $one['status'], "$who: a single row is refused");
			self::assertStringNotContainsString('userentity_id', is_string($one['body']) ? $one['body'] : json_encode($one['body']), "$who: and carries no row data");
		}
	}

	/** Proves that a caller with MASTER_DATA_EDIT can list userobjects and read a single one. */
	public function testCallerWithMasterDataEditReadsUserobjects(): void
	{
		$list = self::send('GET', '/api/objects/userobjects', self::$keys['editor']);
		self::assertSame(200, $list['status']);
		self::assertContains(self::$objectId, array_map(fn ($row) => (int)$row['id'], $list['body']));

		$one = self::send('GET', '/api/objects/userobjects/' . self::$objectId, self::$keys['editor']);
		self::assertSame(200, $one['status']);
		self::assertSame(self::$entityId, (int)$one['body']['userentity_id']);
	}

	/**
	 * Proves that the user field values of a custom entity object are refused with 403 without
	 * USEROBJECTS_READ and returned, with the stored value, to the reader, editor and
	 * administrator.
	 */
	public function testFieldValuesOfACustomEntityObjectNeedUserobjectsRead(): void
	{
		// The data of a custom entity lives in userfield_values under 'userentity-<name>',
		// so this route is the other half of the userobjects gate.
		$path = '/api/userfields/userentity-ce-garage/' . self::$objectId;
		foreach (['zero', 'stock'] as $who)
		{
			$response = self::send('GET', $path, self::$keys[$who]);
			self::assertSame(403, $response['status'], "$who is refused");
			self::assertStringNotContainsString(self::SECRET, is_string($response['body']) ? $response['body'] : json_encode($response['body']), "$who: and the value is absent");
		}

		// ADMIN holds MASTER_DATA_EDIT through the hierarchy.
		foreach (['reader', 'editor', 'admin'] as $who)
		{
			$response = self::send('GET', $path, self::$keys[$who]);
			self::assertSame(200, $response['status'], "$who reads the values");
			self::assertSame(self::SECRET, $response['body']['ce_note'], "$who: with the stored value");
		}
	}

	public function testDefinitionsRequireTheirReadGrants(): void
	{
		foreach (['userentities' => 'ce-garage', 'userfields' => 'ce_manual'] as $entity => $name)
		{
			$path = '/api/objects/' . $entity;
			self::assertSame(403, self::send('GET', $path, self::$keys['zero'])['status']);
			$response = self::send('GET', $path, self::$keys['reader']);
			self::assertSame(200, $response['status']);
			self::assertContains($name, array_column($response['body'], 'name'));
		}
	}

	/**
	 * Proves that a STOCK_VIEW caller can still fetch a userfile referenced by a product user
	 * field, because the file read follows the owning record's permission (#905).
	 */
	public function testStockViewerStillFetchesAFileReferencedFromAProductUserfield(): void
	{
		// Guard for #905: ordinary pages (stock overview, product form) link file and image
		// user fields to /api/files/userfiles/. Gating the group bluntly on MASTER_DATA_EDIT
		// would break them for a STOCK_VIEW caller, so a read follows the owning record's
		// leaf instead (UserfileOwnerPolicy).
		$fileName = base64_encode('manual.txt');
		$upload = self::send('PUT', '/api/files/userfiles/' . $fileName, self::$keys['editor'], 'product manual bytes');
		self::assertSame(204, $upload['status'], 'fixture upload: ' . json_encode($upload['body'] ?? null));

		$productId = (int)self::$db->query("INSERT INTO products(name, location_id, qu_id_purchase, qu_id_stock) SELECT 'ce-product', (SELECT MIN(id) FROM locations), MIN(id), MIN(id) FROM quantity_units RETURNING id")->fetchColumn();
		$fieldId = (int)self::$db->query("SELECT id FROM userfields WHERE entity = 'products' AND name = 'ce_manual'")->fetchColumn();
		self::$db->prepare('INSERT INTO userfield_values(field_id, object_id, value) VALUES (?, ?, ?)')->execute([$fieldId, (string)$productId, $fileName]);

		$products = self::send('GET', '/api/objects/products/' . $productId, self::$keys['stock']);
		self::assertSame(200, $products['status'], 'the STOCK_VIEW caller reads the product');
		self::assertSame($fileName, $products['body']['userfields']['ce_manual'], 'and its user field names the file');

		$file = self::send('GET', '/api/files/userfiles/' . $fileName, self::$keys['stock']);
		self::assertSame(200, $file['status'], 'and the file its user field references');
		self::assertSame('product manual bytes', $file['body']);
	}
}
