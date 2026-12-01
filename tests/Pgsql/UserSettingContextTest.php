<?php

namespace Victual\Tests\Pgsql;

use PDO;
use Victual\Services\DatabaseService;
use Victual\Services\RecipesService;
use Victual\Tests\Support\PgsqlSchemaTestCase;

/**
 * Which user's settings SQL resolves, through the paths the application reads them on
 * (issue #1183).
 *
 * `victual_user_setting()` resolves a setting for the acting user, and four views depend on
 * it: `products_volatile_status` (the due-soon threshold), and through it
 * `recipes_pos_resolved`, `recipes_resolved` and `recipes_missing_product_counts`. The
 * fixture makes the difference visible: one product is due in three days, and the three
 * users' `stock_due_soon_days` put it inside the window for one of them only.
 *
 * | user | stock_due_soon_days | current_due_status | recipe due_score |
 * |------|---------------------|--------------------|------------------|
 * | 1    | 1                   | ok                 | 0                |
 * | A    | 10                  | due_soon           | 1                |
 * | B    | 2                   | ok                 | 0                |
 *
 * User 1 matters because `victual_user_setting()` falls back to it when no acting user is
 * established (db/pgsql/baseline/03_functions.sql). This fix keeps that fallback; who a
 * caller with no user reads is ADR-0059 open question 1.
 *
 * The cases in this class characterize behaviour that held before the fix and must still
 * hold after it. The isolation cases are in UserSettingContextIsolationTest.
 */
class UserSettingContextTest extends PgsqlSchemaTestCase
{
	protected const USER_A = 9101;
	protected const USER_B = 9102;
	protected const RECIPE_ID = 9201;

	protected static PDO $db;

	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();

		self::$db = self::Pdo();
		self::$db->exec("INSERT INTO users (id, username, password) VALUES (" . self::USER_A . ", 'usercontext-a', 'fixture'), (" . self::USER_B . ", 'usercontext-b', 'fixture')");
		self::$db->exec("DELETE FROM user_settings WHERE key = 'stock_due_soon_days'");
		self::$db->exec("INSERT INTO user_settings (user_id, key, value) VALUES (1, 'stock_due_soon_days', '1'), (" . self::USER_A . ", 'stock_due_soon_days', '10'), (" . self::USER_B . ", 'stock_due_soon_days', '2')");

		self::$db->exec("INSERT INTO products (id, name, location_id, qu_id_purchase, qu_id_stock) VALUES (9301, 'usercontext-product', 2, 2, 2)");
		$bestBefore = date('Y-m-d', strtotime('+3 days'));
		self::$db->exec("INSERT INTO stock (product_id, location_id, best_before_date, amount, stock_id, open, purchased_date) VALUES (9301, 2, '$bestBefore', 1, 'usercontext-1', 0, CURRENT_DATE)");

		self::$db->exec("INSERT INTO recipes (id, name, base_servings, desired_servings) VALUES (" . self::RECIPE_ID . ", 'usercontext-recipe', 1, 1)");
		self::$db->exec("INSERT INTO recipes_pos (recipe_id, product_id, amount, qu_id) VALUES (" . self::RECIPE_ID . ", 9301, 1, 2)");
	}

	protected function tearDown(): void
	{
		$pdo = DatabaseService::GetInstance()->GetDbConnectionRaw();
		while ($pdo->inTransaction())
		{
			$pdo->rollBack();
		}

		parent::tearDown();
	}

	/**
	 * `victual_user_setting('stock_due_soon_days')`, read through the application's raw-SQL
	 * path.
	 */
	protected static function settingValue(): ?string
	{
		return DatabaseService::GetInstance()->ExecuteDbQuery("SELECT victual_user_setting('stock_due_soon_days') AS v")->fetchColumn();
	}

	/**
	 * The fixture product's due status, read through LessQL.
	 */
	protected static function dueStatus(): string
	{
		return DatabaseService::GetInstance()->GetDbConnection()->products_volatile_status()->where('product_id', 9301)->fetch()['current_due_status'];
	}

	/**
	 * The fixture recipe's due_score, read the way the recipes page and API read it.
	 */
	protected static function recipeDueScore(): int
	{
		return (int)RecipesService::GetInstance()->GetRecipesResolved('recipe_id = ?', [self::RECIPE_ID])->fetch()['due_score'];
	}

	/**
	 * The fixture recipe position's due_score, read through ExecuteDbQuery() with no
	 * parameters - which runs the statement twice, once through PDO::exec() and once through
	 * PDO::query().
	 */
	protected static function recipePositionDueScore(): int
	{
		foreach (RecipesService::GetInstance()->GetRecipesPosResolved() as $row)
		{
			if ((int)$row->recipe_id === self::RECIPE_ID)
			{
				return (int)$row->due_score;
			}
		}

		self::fail('the fixture recipe position is missing from recipes_pos_resolved');
	}

	/**
	 * What each read path resolves to for the user the request acts for.
	 */
	protected static function observe(): array
	{
		return [
			'setting' => self::settingValue(),
			'status' => self::dueStatus(),
			'recipe' => self::recipeDueScore(),
			'position' => self::recipePositionDueScore(),
		];
	}

	protected static function expected(int $userId): array
	{
		return match ($userId)
		{
			1 => ['setting' => '1', 'status' => 'ok', 'recipe' => 0, 'position' => 0],
			self::USER_A => ['setting' => '10', 'status' => 'due_soon', 'recipe' => 1, 'position' => 1],
			self::USER_B => ['setting' => '2', 'status' => 'ok', 'recipe' => 0, 'position' => 0],
		};
	}

	public function testSequentialRequestsOnOneConnectionReadEachUsersSettings(): void
	{
		$service = DatabaseService::GetInstance();
		$backend = $service->ExecuteDbQuery('SELECT pg_backend_pid()')->fetchColumn();

		foreach ([self::USER_A, self::USER_B, self::USER_A, 1, self::USER_B] as $userId)
		{
			$service->SetCurrentUserId($userId);
			$this->assertSame(self::expected($userId), self::observe(), "acting as user $userId");
		}

		$this->assertSame($backend, $service->ExecuteDbQuery('SELECT pg_backend_pid()')->fetchColumn(), 'every request above ran on one physical connection');
	}

	public function testReadsInsideATransactionResolveTheActingUser(): void
	{
		$service = DatabaseService::GetInstance();

		foreach ([self::USER_A, self::USER_B] as $userId)
		{
			$service->SetCurrentUserId($userId);
			$observed = $service->InTransaction(fn() => self::observe());
			$this->assertSame(self::expected($userId), $observed, "acting as user $userId inside InTransaction()");
		}
	}

	public function testALazyLessQlResultResolvesTheActingUserWhenItIsRead(): void
	{
		// The recipes page hands Blade an unexecuted LessQL result, which runs its query when
		// the template iterates it, not where the controller built it.
		$service = DatabaseService::GetInstance();
		$service->SetCurrentUserId(self::USER_A);
		$result = RecipesService::GetInstance()->GetRecipesResolved('recipe_id = ?', [self::RECIPE_ID]);

		$this->assertSame(1, (int)$result->fetch()['due_score']);
	}

	public function testAConnectionNeverToldAUserReadsUserOnesSettings(): void
	{
		$fresh = self::freshConnection();

		$this->assertSame('1', $fresh->query("SELECT victual_user_setting('stock_due_soon_days')")->fetchColumn());
		$this->assertSame('ok', $fresh->query('SELECT current_due_status FROM products_volatile_status WHERE product_id = 9301')->fetchColumn());
	}

	/**
	 * A second physical connection to this class's schema.
	 */
	protected static function freshConnection(): PDO
	{
		$dsn = 'pgsql:host=' . getenv('PGHOST') . ';port=' . getenv('PGPORT') . ';dbname=' . getenv('PHPUNIT_DB_NAME');
		$pdo = new PDO($dsn, getenv('PGUSER'), getenv('PGPASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
		$pdo->exec('SET search_path TO ' . self::Schema() . ', public');

		return $pdo;
	}
}
