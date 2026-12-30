<?php

namespace Victual\Tests\Pgsql;

use PDO;
use Victual\Services\ApiKeyService;
use Victual\Tests\Support\PgsqlSchemaTestCase;
use Victual\Tests\Support\Subprocess;

/**
 * Issue #782: POST /api/stock/products/{keep}/merge/{remove} deletes the second product
 * (StockService::MergeProducts() ends in DELETE FROM products) but checked only STOCK_EDIT,
 * which the seeded Adult role holds through STOCK. Deleting a product through
 * DELETE /api/objects/products/{id} needs MASTER_DATA_EDIT, and so does chore merge.
 *
 * Maintainer decisions, 2026-10-12 (datagen24, on #782): product merge first required
 * MASTER_DATA_EDIT, as chore merge does; later the same day, BOTH STOCK_EDIT and
 * MASTER_DATA_EDIT, because a merge rewrites stock and irreversibly deletes shared master
 * data. Both are checked before anything is changed.
 *
 * Every request is its own process (tests/Pgsql/request-subprocess-helper.php), for the
 * reason RecipeRouteAuthzTest gives: the authentication middleware define()s the acting
 * user, and PHP cannot redefine a constant.
 */
class MergeProductsPermissionTest extends PgsqlSchemaTestCase
{
	private static PDO $db;

	/** @var array<string,string> plaintext API keys by caller name */
	private static array $keys = [];

	private static int $locationId;

	/**
	 * Creates a location and three users, each with an API key: one holding the Adult role, one
	 * with MASTER_DATA_EDIT only, and one with both STOCK_ENTRIES_UPDATE and PRODUCTS_MERGE.
	 */
	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();

		self::$db = self::Pdo();
		self::$locationId = self::insertRow('locations', ['name' => 'Merge Authz Location']);

		$insertUser = self::$db->prepare('INSERT INTO users(id, username, password) VALUES (?, ?, ?)');

		// The built-in ADULT role (STOCK and more, never MASTER_DATA_EDIT -
		// db/pgsql/roles-seed.sql), granted through user_roles the way a household assigns it.
		$insertUser->execute([9700, 'merge-authz-adult', 'fixture']);
		self::$db->exec('INSERT INTO user_roles(user_id, role_id) SELECT 9700, id FROM roles WHERE code = \'ADULT\'');
		self::$keys['adult-role'] = self::issueKey(9700);

		// MASTER_DATA_EDIT and nothing else: no stock permission, so no merge.
		$insertUser->execute([9701, 'merge-authz-master-data', 'fixture']);
		self::$db->exec('INSERT INTO user_permissions (user_id, permission_id) SELECT 9701, id FROM permission_hierarchy WHERE name = \'MASTER_DATA_EDIT\'');
		self::$keys['master-data-edit'] = self::issueKey(9701);

		// STOCK_ENTRIES_UPDATE and PRODUCTS_MERGE, each a direct grant and nothing else.
		$insertUser->execute([9702, 'merge-authz-both', 'fixture']);
		self::$db->exec('INSERT INTO user_permissions (user_id, permission_id) SELECT 9702, id FROM permission_hierarchy WHERE name IN (\'STOCK_ENTRIES_UPDATE\', \'PRODUCTS_MERGE\')');
		self::$keys['both'] = self::issueKey(9702);
	}

	// ------------------------------------------------------------------------------
	// Helpers
	// ------------------------------------------------------------------------------

	/** Inserts a key row the way ApiKeyService::CreateApiKey() stores one, and returns its plaintext. */
	private static function issueKey(int $userId): string
	{
		$plaintext = bin2hex(random_bytes(25));
		$stmt = self::$db->prepare("INSERT INTO api_keys (api_key, key_hint, user_id, expires, key_type, read_only) VALUES (?, ?, ?, now() + interval '30 days', ?, 0)");
		$stmt->execute([ApiKeyService::HashKey($plaintext), substr($plaintext, -4), $userId, ApiKeyService::API_KEY_TYPE_DEFAULT]);

		return $plaintext;
	}

	/** @return array{status: int, body: mixed} */
	private static function send(string $method, string $path, string $apiKey): array
	{
		$spec = ['method' => $method, 'path' => $path, 'headers' => ['VICTUAL-API-KEY' => $apiKey]];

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

	/** Inserts one row into $table from the column map and returns the new id. */
	private static function insertRow(string $table, array $columns): int
	{
		$names = implode(', ', array_keys($columns));
		$placeholders = implode(', ', array_fill(0, count($columns), '?'));
		$statement = self::$db->prepare("INSERT INTO $table ($names) VALUES ($placeholders) RETURNING id");
		$statement->execute(array_values($columns));

		return (int)$statement->fetchColumn();
	}

	/**
	 * Inserts a product at the shared test location with the unit 2 for purchase, stock,
	 * consume and price, and returns its id.
	 */
	private static function insertProduct(string $name): int
	{
		return self::insertRow('products', [
			'name' => $name,
			'location_id' => self::$locationId,
			'qu_id_purchase' => 2,
			'qu_id_stock' => 2,
			'qu_id_consume' => 2,
			'qu_id_price' => 2,
		]);
	}

	/** @param int[] $ids */
	private static function existingProducts(array $ids): array
	{
		$rows = self::$db->query('SELECT id FROM products WHERE id IN (' . implode(', ', array_map('intval', $ids)) . ') ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);

		return array_map('intval', $rows);
	}

	// ------------------------------------------------------------------------------
	// Tests
	// ------------------------------------------------------------------------------

	/**
	 * Proves that a caller holding the Adult role is refused a product merge with 403 and a
	 * missing PRODUCTS_MERGE message, and both products remain.
	 */
	public function testTheAdultRoleCannotMergeProducts(): void
	{
		$keep = self::insertProduct('Merge Authz Keep (adult)');
		$remove = self::insertProduct('Merge Authz Remove (adult)');

		$response = self::send('POST', "/api/stock/products/$keep/merge/$remove", self::$keys['adult-role']);

		self::assertSame(403, $response['status'], 'STOCK (through the Adult role) must not delete a product by merging it');
		self::assertSame('Permission missing: PRODUCTS_MERGE', $response['body']['error_message'] ?? null);
		self::assertSame([$keep, $remove], self::existingProducts([$keep, $remove]), 'A refused merge leaves both products in place');
	}

	/**
	 * Proves that MASTER_DATA_EDIT alone is refused a product merge with 403 and a missing
	 * STOCK_ENTRIES_UPDATE message, and both products remain.
	 */
	public function testMasterDataEditWithoutStockEditCannotMergeProducts(): void
	{
		$keep = self::insertProduct('Merge Authz Keep (master data)');
		$remove = self::insertProduct('Merge Authz Remove (master data)');

		$response = self::send('POST', "/api/stock/products/$keep/merge/$remove", self::$keys['master-data-edit']);

		self::assertSame(403, $response['status'], 'MASTER_DATA_EDIT alone must not merge: the merge also rewrites stock');
		self::assertSame('Permission missing: STOCK_ENTRIES_UPDATE', $response['body']['error_message'] ?? null);
		self::assertSame([$keep, $remove], self::existingProducts([$keep, $remove]), 'A refused merge leaves both products in place');
	}

	/**
	 * Proves that a caller with both STOCK_ENTRIES_UPDATE and PRODUCTS_MERGE merges two products,
	 * getting 204 with the merged-away product deleted.
	 */
	public function testStockEditAndMasterDataEditTogetherMergeProducts(): void
	{
		$keep = self::insertProduct('Merge Authz Keep (both)');
		$remove = self::insertProduct('Merge Authz Remove (both)');

		$response = self::send('POST', "/api/stock/products/$keep/merge/$remove", self::$keys['both']);

		self::assertSame(204, $response['status'], 'STOCK_ENTRIES_UPDATE and PRODUCTS_MERGE together merge: ' . json_encode($response['body'] ?? null));
		self::assertSame([$keep], self::existingProducts([$keep, $remove]), 'The merged-away product is deleted');
	}
}
