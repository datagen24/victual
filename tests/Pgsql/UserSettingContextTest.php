<?php

namespace Victual\Tests\Pgsql;

use PDO;
use Victual\Services\Database\PostgresDialect;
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
 * The first four cases characterize behaviour that held before the fix and must still
 * hold after it; they were committed, passing, before the fix. The cases after them are the
 * isolation the fix adds: the acting user reaches the database as a transaction-local
 * setting only (ADR-0059 decision 8), so nothing a request did is left on the server
 * session for whichever caller uses it next. "The session" below is the server session
 * behind DatabaseService's connection, read with a raw query that DatabaseService does not
 * see - the view a pooler's next client gets of it. UserSettingContextPgBouncerTest asks
 * the same questions through a transaction-mode PgBouncer.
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

	public function testLessQlsRawQueryResolvesTheActingUser(): void
	{
		// LessQL's query() runs SQL text directly. Nothing in the application calls it today;
		// it goes through the same guard as select() so that a caller added later does too.
		$service = DatabaseService::GetInstance();
		$service->SetCurrentUserId(self::USER_A);

		$value = $service->GetDbConnection()->query("SELECT victual_user_setting('stock_due_soon_days')")->fetchColumn();

		$this->assertSame('10', $value);
		self::assertSessionCarriesNoUser("LessQL's query()");
	}

	public function testAConnectionNeverToldAUserReadsUserOnesSettings(): void
	{
		$fresh = self::freshConnection();

		$this->assertSame('1', $fresh->query("SELECT victual_user_setting('stock_due_soon_days')")->fetchColumn());
		$this->assertSame('ok', $fresh->query('SELECT current_due_status FROM products_volatile_status WHERE product_id = 9301')->fetchColumn());
	}

	/**
	 * What the server session behind DatabaseService's connection holds for
	 * victual.user_id, read without DatabaseService: null when the setting was never
	 * created, '' when a transaction-local value has ended.
	 */
	protected static function sessionValue(): ?string
	{
		$value = DatabaseService::GetInstance()->GetDbConnectionRaw()->query("SELECT current_setting('victual.user_id', true)")->fetchColumn();

		return $value === false ? null : $value;
	}

	/**
	 * The setting as the next caller on the session resolves it, without telling it a user.
	 */
	protected static function nextCallerSetting(): string
	{
		return DatabaseService::GetInstance()->GetDbConnectionRaw()->query("SELECT victual_user_setting('stock_due_soon_days')")->fetchColumn();
	}

	protected static function assertSessionCarriesNoUser(string $after): void
	{
		self::assertContains(self::sessionValue(), [null, ''], "the session still carries a user after $after");
		self::assertSame('1', self::nextCallerSetting(), "the next caller did not resolve user 1's settings after $after");
		self::assertFalse(DatabaseService::GetInstance()->GetDbConnectionRaw()->inTransaction(), "a transaction is still open after $after");
	}

	public function testSettingTheActingUserSendsNothingToTheSession(): void
	{
		DatabaseService::GetInstance()->SetCurrentUserId(self::USER_A);

		self::assertSessionCarriesNoUser('SetCurrentUserId()');
	}

	public function testANextRequestWithoutAnAssignmentDoesNotInheritThePreviousUser(): void
	{
		$service = DatabaseService::GetInstance();
		$service->SetCurrentUserId(self::USER_A);
		$this->assertSame(self::expected(self::USER_A), self::observe());

		self::assertSessionCarriesNoUser("user A's reads");

		// The next request on this connection never authenticates, so nothing assigns a user.
		$service->SetCurrentUserId(null);
		$this->assertSame(self::expected(1), self::observe(), 'a request with no acting user resolved somebody else');
	}

	public function testClearingTheActingUserMidTransactionDoesNotKeepThePreviousOne(): void
	{
		// No caller does this today. A request with no acting user must still never read as
		// whoever an earlier statement in the same transaction acted for.
		$service = DatabaseService::GetInstance();
		$service->SetCurrentUserId(self::USER_A);

		$observed = $service->InTransaction(function () use ($service)
		{
			$observed = [self::observe()];
			$service->SetCurrentUserId(null);
			$observed[] = self::observe();
			$observed[] = (string)$service->ExecuteDbQuery('SELECT 1')->fetchColumn();

			return $observed;
		});

		$this->assertSame(self::expected(self::USER_A), $observed[0]);
		$this->assertSame(self::expected(1), $observed[1], "the read after clearing the acting user still resolved user A's settings");
		$this->assertSame('1', $observed[2]);
		self::assertSessionCarriesNoUser('clearing the acting user mid-transaction');
	}

	public function testNothingLeaksAfterACommit(): void
	{
		$service = DatabaseService::GetInstance();
		$service->SetCurrentUserId(self::USER_A);

		$observed = $service->InTransaction(function () use ($service)
		{
			$observed = self::observe();
			$service->ExecuteDbStatement("UPDATE products SET description = 'committed' WHERE id = 9301");

			return $observed;
		});

		$this->assertSame(self::expected(self::USER_A), $observed);
		self::assertSessionCarriesNoUser('a commit');
	}

	public function testNothingLeaksAfterARollback(): void
	{
		$service = DatabaseService::GetInstance();
		$service->SetCurrentUserId(self::USER_A);
		$observed = null;

		try
		{
			$service->InTransaction(function () use (&$observed)
			{
				$observed = self::observe();
				throw new \RuntimeException('refused');
			});
			$this->fail('InTransaction() swallowed the exception');
		}
		catch (\RuntimeException $ex)
		{
			$this->assertSame('refused', $ex->getMessage());
		}

		$this->assertSame(self::expected(self::USER_A), $observed);
		self::assertSessionCarriesNoUser('a rollback');
	}

	public function testNothingLeaksWhenTheReadingStatementItselfFails(): void
	{
		$service = DatabaseService::GetInstance();
		$service->SetCurrentUserId(self::USER_A);

		try
		{
			// Fails in the database, inside the transaction the guard opened for it.
			$service->ExecuteDbQuery("SELECT 1 / (victual_user_setting('stock_due_soon_days')::int - 10)");
			$this->fail('the division by zero was not raised');
		}
		catch (\PDOException $ex)
		{
			$this->assertSame('22012', $ex->getCode());
		}

		self::assertSessionCarriesNoUser('a failing statement');
		$this->assertSame(self::expected(self::USER_A), self::observe(), 'the connection is not usable after the failure');
	}

	public function testTheContextSurvivesSavepointsTheApplicationRollsBackTo(): void
	{
		// StockService::MergeProducts and both idempotency services roll back to a savepoint
		// inside a transaction and carry on. The context was established before the
		// savepoint, so rolling back to it keeps it.
		$service = DatabaseService::GetInstance();
		$service->SetCurrentUserId(self::USER_A);

		$observed = $service->InTransaction(function () use ($service)
		{
			$observed = [self::observe()];

			$service->ExecuteDbStatement('SAVEPOINT usercontext_check');
			$observed[] = self::observe();
			$service->ExecuteDbStatement('ROLLBACK TO SAVEPOINT usercontext_check');
			$observed[] = self::observe();
			$service->ExecuteDbStatement('RELEASE SAVEPOINT usercontext_check');
			$observed[] = self::observe();

			return $observed;
		});

		$this->assertSame(array_fill(0, 4, self::expected(self::USER_A)), $observed);
		self::assertSessionCarriesNoUser('a transaction with savepoints');
	}

	public function testAContextFirstEstablishedInsideARolledBackSavepointIsEstablishedAgain(): void
	{
		// ROLLBACK TO SAVEPOINT undoes a setting made after the savepoint. The first read of
		// this transaction comes after the savepoint, so the context it established is undone,
		// and the next read has to establish it again rather than trust that it is there.
		$service = DatabaseService::GetInstance();
		$service->SetCurrentUserId(self::USER_B);

		$observed = $service->InTransaction(function () use ($service)
		{
			$service->ExecuteDbStatement('SAVEPOINT usercontext_inner');
			$observed = [self::observe()];
			$service->ExecuteDbStatement('ROLLBACK TO SAVEPOINT usercontext_inner');
			$observed[] = self::sessionValue();
			$observed[] = self::observe();

			return $observed;
		});

		$this->assertSame(self::expected(self::USER_B), $observed[0]);
		$this->assertContains($observed[1], [null, ''], 'the savepoint rollback did not undo the setting, so this case tests nothing');
		$this->assertSame(self::expected(self::USER_B), $observed[2], 'the read after the savepoint rollback lost the context');
		self::assertSessionCarriesNoUser('a savepoint rollback');
	}

	public function testATransactionOpenedOutsideInTransactionGetsTheContextBeforeEachRead(): void
	{
		// DatabaseMigrationService and TimestampMigration open transactions directly on the
		// PDO. Nothing tells DatabaseService when those end, so it establishes the context
		// before every reading statement in them rather than once.
		$service = DatabaseService::GetInstance();
		$pdo = $service->GetDbConnectionRaw();
		$service->SetCurrentUserId(self::USER_B);

		$pdo->beginTransaction();
		$pdo->exec('SAVEPOINT usercontext_foreign');
		$first = self::observe();
		$pdo->exec('ROLLBACK TO SAVEPOINT usercontext_foreign');
		$second = self::observe();
		$pdo->commit();

		$this->assertSame(self::expected(self::USER_B), $first);
		$this->assertSame(self::expected(self::USER_B), $second, 'the read after the savepoint rollback lost the context');
		self::assertSessionCarriesNoUser('a transaction opened on the PDO');
	}

	public function testStatementsThatReadNoSettingGetNoTransaction(): void
	{
		$service = DatabaseService::GetInstance();
		$service->SetCurrentUserId(self::USER_A);

		$this->assertSame('1', (string)$service->ExecuteDbQuery('SELECT 1')->fetchColumn());
		$this->assertSame(0,(int)$service->GetDbConnection()->products()->where('id', -1)->count());
		$this->assertFalse($service->GetDbConnectionRaw()->inTransaction());
		self::assertSessionCarriesNoUser('reads that name no dependent object');
	}

	public function testTheDependentsListMatchesTheCatalogue(): void
	{
		// Every view that calls victual_user_setting(), directly or through other views.
		$catalogue = self::Pdo()->query(<<<'SQL'
			WITH RECURSIVE dependent(oid) AS (
				SELECT DISTINCT r.ev_class
				FROM pg_depend d
				JOIN pg_rewrite r ON r.oid = d.objid
				WHERE d.classid = 'pg_rewrite'::regclass
					AND d.refclassid = 'pg_proc'::regclass
					AND d.refobjid = 'victual_user_setting(text)'::regprocedure
				UNION
				SELECT r.ev_class
				FROM dependent
				JOIN pg_depend d ON d.refobjid = dependent.oid AND d.refclassid = 'pg_class'::regclass AND d.classid = 'pg_rewrite'::regclass
				JOIN pg_rewrite r ON r.oid = d.objid
				WHERE r.ev_class <> dependent.oid
			)
			SELECT c.relname FROM dependent JOIN pg_class c ON c.oid = dependent.oid ORDER BY 1
			SQL)->fetchAll(PDO::FETCH_COLUMN);

		// SQL-language and PL/pgSQL bodies record no dependencies, so ask their text.
		$functions = self::Pdo()->query(<<<'SQL'
			SELECT p.proname
			FROM pg_proc p
			JOIN pg_namespace n ON n.oid = p.pronamespace
			WHERE n.nspname = current_schema()
				AND p.proname <> 'victual_user_setting'
				AND p.prosrc ~ 'victual_user_setting|victual\.user_id'
			SQL)->fetchAll(PDO::FETCH_COLUMN);

		$listed = array_values(array_diff(PostgresDialect::ACTING_USER_DEPENDENTS, ['victual_user_setting']));
		sort($listed);

		$this->assertSame($listed, $catalogue, 'PostgresDialect::ACTING_USER_DEPENDENTS no longer matches the views that depend on victual_user_setting()');
		$this->assertSame([], $functions, 'a function body reads the acting user; DatabaseService cannot see it through a view name');
	}

	public function testTheDependentsPatternMatchesWholeNamesOnly(): void
	{
		$dialect = new PostgresDialect();

		$this->assertTrue($dialect->ReadsActingUserSettings('SELECT * FROM recipes_resolved WHERE recipe_id = ?'));
		$this->assertTrue($dialect->ReadsActingUserSettings('SELECT * FROM "Recipes_Pos_Resolved"'));
		$this->assertTrue($dialect->ReadsActingUserSettings("SELECT victual_user_setting('x')"));
		$this->assertFalse($dialect->ReadsActingUserSettings('SELECT * FROM recipes_resolved_cache'));
		$this->assertFalse($dialect->ReadsActingUserSettings('SELECT * FROM my_recipes_resolved'));
		$this->assertFalse($dialect->ReadsActingUserSettings('SELECT * FROM uihelper_stock_current_overview'));
	}

	/**
	 * A second physical connection to this class's database.
	 */
	protected static function freshConnection(): PDO
	{
		$dsn = 'pgsql:host=' . getenv('PGHOST') . ';port=' . getenv('PGPORT') . ';dbname=' . getenv('PHPUNIT_DB_NAME');
		$pdo = new PDO($dsn, getenv('PGUSER'), getenv('PGPASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
		$pdo->exec('SET search_path TO ' . self::Schema() . ', public');

		return $pdo;
	}
}
