<?php

namespace Victual\Tests\Pgsql;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Victual\Services\ApiKeyService;
use Victual\Services\StockService;
use Victual\Tests\Support\PgsqlSchemaTestCase;
use Victual\Tests\Support\ServerLog;
use Victual\Tests\Support\Subprocess;

/**
 * The refill routes (ADR-0042) through the whole middleware stack, one process per request
 * (tests/Pgsql/request-subprocess-helper.php), because the acting user is a constant per process.
 * What this adds to ConsumptionRefillServiceTest: the status codes and the error token on the wire,
 * strict JSON types, the shapes and formats a native client decodes, the user setting's range, and
 * that a hidden recipe and a missing one answer the same.
 */
class ConsumptionRefillApiTest extends PgsqlSchemaTestCase
{
	private const INSTANT = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z$/';
	private const DATE = '/^\d{4}-\d{2}-\d{2}$/';

	private static PDO $db;
	/** @var array<string,string> plaintext keys */
	private static array $keys = [];
	/** @var array<string,int> */
	private static array $users = [];
	private static int $unit;
	private static int $location;
	private static int $product;

	/** Creates five users (owner, editor, reader, stranger, nobody) with their grants and API keys, a read-only key for the owner, and a product with 30 units in stock. */
	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();

		self::$db = self::Pdo();
		$grants = ['owner' => ['STOCK_VIEW', 'STOCK_CONSUME', 'STOCK_EDIT'], 'editor' => ['STOCK_VIEW'], 'reader' => ['STOCK_VIEW'],
			'stranger' => ['STOCK_VIEW', 'STOCK_CONSUME'], 'nobody' => []];
		$next = 9501;
		foreach ($grants as $name => $names)
		{
			$id = $next++;
			self::$users[$name] = $id;
			self::$db->exec("INSERT INTO users (id, username, password) VALUES ($id, 'rfapi-$name', 'fixture')");
			foreach ($names as $permission)
			{
				self::$db->prepare('INSERT INTO user_permissions (user_id, permission_id) SELECT ?, id FROM permission_hierarchy WHERE name = ?')->execute([$id, $permission]);
			}
			self::$keys[$name] = self::key($id, 0);
		}
		self::$keys['readonly'] = self::key(self::$users['owner'], 1);

		self::$unit = (int)self::$db->query("INSERT INTO quantity_units (name) VALUES ('RFAPI tablet') RETURNING id")->fetchColumn();
		self::$location = (int)self::$db->query("INSERT INTO locations (name) VALUES ('RFAPI organizer') RETURNING id")->fetchColumn();
		$statement = self::$db->prepare('INSERT INTO products (name, location_id, qu_id_purchase, qu_id_stock, qu_id_consume, qu_id_price) VALUES (?, ?, ?, ?, ?, ?) RETURNING id');
		$statement->execute(['RFAPI product', self::$location, self::$unit, self::$unit, self::$unit, self::$unit]);
		self::$product = (int)$statement->fetchColumn();
		StockService::GetInstance()->AddProduct(self::$product, 30, '2999-12-31', StockService::TRANSACTION_TYPE_PURCHASE, '2026-01-01', null, self::$location);
	}

	/** Inserts an API key for the user, read-only or not, and returns its plaintext. */
	private static function key(int $userId, int $readOnly): string
	{
		$plaintext = bin2hex(random_bytes(25));
		self::$db->prepare("INSERT INTO api_keys (api_key, key_hint, user_id, expires, key_type, read_only) VALUES (?, ?, ?, now() + interval '30 days', ?, ?)")
			->execute([ApiKeyService::HashKey($plaintext), substr($plaintext, -4), $userId, ApiKeyService::API_KEY_TYPE_DEFAULT, $readOnly]);

		return $plaintext;
	}

	/** @return array{status: int, body: mixed, headers: array} */
	private static function send(string $method, string $path, ?string $as, mixed $body = null, ?string $rawBody = null, string $contentType = 'application/json', ?string $clientEncoding = null, ?callable $whileRunning = null): array
	{
		$spec = ['method' => $method, 'path' => $path];
		if ($rawBody !== null)
		{
			$spec['rawBody'] = $rawBody;
			$spec['headers']['Content-Type'] = $contentType;
		}
		elseif ($body !== null)
		{
			$spec['body'] = $body;
		}
		if ($as !== null)
		{
			$spec['headers']['VICTUAL-API-KEY'] = self::$keys[$as];
		}

		$inherited = array_filter(array_merge($_SERVER, $_ENV), 'is_scalar');
		$env = array_merge($inherited, [
			'RBAC_TEST_SCHEMA' => self::Schema(), 'PHPUNIT_DB_NAME' => getenv('PHPUNIT_DB_NAME'), 'VICTUAL_DATAPATH' => getenv('VICTUAL_DATAPATH'),
			'PGHOST' => getenv('PGHOST'), 'PGPORT' => getenv('PGPORT'), 'PGUSER' => getenv('PGUSER'), 'PGPASSWORD' => getenv('PGPASSWORD'), 'VICTUAL_ROOT' => VICTUAL_ROOT_PATH,
			'VICTUAL_DB_TRACE' => 'off',
		]);
		if ($clientEncoding !== null)
		{
			$env['PGCLIENTENCODING'] = $clientEncoding;
		}
		$process = Subprocess::start([PHP_BINARY, __DIR__ . '/request-subprocess-helper.php', base64_encode(json_encode($spec))], $env);
		try
		{
			if ($whileRunning !== null)
			{
				$whileRunning();
			}
			$finished = Subprocess::Completed($process->finish());
		}
		finally
		{
			$process->abort();
		}
		$output = $finished['stdout'];
		$errors = $finished['stderr'];

		$start = strrpos($output, '{"status"');
		$response = $start === false ? null : json_decode(substr($output, $start), true);
		self::assertIsArray($response, "the request helper printed no JSON. stdout: $output stderr: $errors");
		$decoded = json_decode((string)$response['body'], true);
		$response['body'] = is_array($decoded) ? $decoded : $response['body'];

		return $response;
	}

	/** Creates a one-line consumption recipe as the given user over HTTP, shares it with the editor (edit right) and the reader, and returns its id. */
	private static function recipe(string $as = 'owner'): int
	{
		$response = self::send('POST', '/api/consumption/recipes', $as, ['name' => 'RFAPI recipe', 'lines' => [['product_id' => self::$product, 'amount' => 1, 'qu_id' => self::$unit]]]);
		self::assertSame(200, $response['status'], json_encode($response['body']));
		$id = (int)$response['body']['created_object_id'];
		foreach (['editor' => ['edit' => true], 'reader' => []] as $name => $rights)
		{
			$share = self::send('POST', "/api/consumption/recipes/$id/shares", $as, ['user_id' => self::$users[$name]] + $rights);
			self::assertSame(204, $share['status'], json_encode($share['body']));
		}

		return $id;
	}

	/** Records a refill fill on the recipe over HTTP, expects 201 and returns the refill state from the response body. */
	private static function fill(int $id, string $date = '2026-01-01', ?int $days = 90, string $as = 'owner'): array
	{
		$response = self::send('POST', "/api/consumption/recipes/$id/refill/fills?as_of=2026-03-01", $as, ['filled_on' => $date, 'supplied_days' => $days]);
		self::assertSame(201, $response['status'], json_encode($response['body']));

		return $response['body'];
	}

	/**
	 * Lists every refill route as [method, path, body] for the given recipe and order ids.
	 *
	 * @return list<array{0: string, 1: string, 2: ?array}>
	 */
	private function allRoutes(int $recipe = 1, int $other = 1): array
	{
		return [
			['GET', "/api/consumption/recipes/$recipe/refill", null],
			['PUT', "/api/consumption/recipes/$recipe/refill", []],
			['POST', "/api/consumption/recipes/$recipe/refill/fills", ['filled_on' => '2026-01-01']],
			['POST', "/api/consumption/recipes/$recipe/refill/fills/$other/void", ['reason' => 'x']],
			['POST', "/api/consumption/recipes/$recipe/refill/orders", ['ordered_on' => '2026-01-01']],
			['POST', "/api/consumption/recipes/$recipe/refill/orders/$other/receive", ['filled_on' => '2026-01-01']],
			['POST', "/api/consumption/recipes/$recipe/refill/orders/$other/cancel", []],
			['GET', '/api/refills', null],
			['GET', '/api/refills/notices', null],
			['POST', '/api/refills/notices/ack', ['notice_key' => "$recipe:due:2026-01-01"]],
		];
	}

	/** Every refill route answers 401 with no key and 403 for an account holding no permissions. */
	public function testAnUnauthenticatedCallIsRefusedAndAnAccountWithNoGrantsGets403OnEveryRoute(): void
	{
		foreach ($this->allRoutes() as [$method, $path, $body])
		{
			self::assertSame(401, self::send($method, $path, null, $body)['status'], "$method $path unauthenticated");
			self::assertSame(403, self::send($method, $path, 'nobody', $body)['status'], "$method $path with no grants");
		}
	}

	/** On every recipe route a recipe the caller cannot see and a nonexistent one give the same 404 not_found response, and the refused requests write nothing. */
	public function testAHiddenRecipeAndAMissingOneAnswerTheSameOnEveryRecipeRoute(): void
	{
		$id = self::recipe();
		self::fill($id);
		$order = self::send('POST', "/api/consumption/recipes/$id/refill/orders?as_of=2026-03-01", 'owner', ['ordered_on' => '2026-03-01'])['body']['open_order']['id'];

		foreach ($this->allRoutes($id, $order) as $index => [$method, $path, $body])
		{
			if (!str_contains($path, '/recipes/'))
			{
				continue;
			}

			$missingPath = str_replace("/recipes/$id/", '/recipes/987654/', $path);
			$hidden = self::send($method, $path, 'stranger', $body);
			$missing = self::send($method, $missingPath, 'stranger', $body);

			self::assertSame(404, $hidden['status'], "$method $path");
			self::assertSame($missing['status'], $hidden['status']);
			self::assertSame($missing['body'], $hidden['body'], "$method $path: the same status and the same body");
			self::assertSame('not_found', $hidden['body']['error']);
		}

		self::assertSame(1, (int)self::$db->query("SELECT count(*) FROM consumption_refill_fills WHERE recipe_id = $id")->fetchColumn(), 'no refused request wrote');
		self::assertSame('open', self::$db->query("SELECT state FROM consumption_refill_orders WHERE recipe_id = $id")->fetchColumn());
	}

	/** Walks the refill lifecycle over HTTP (empty state, fill, settings, order, receive, void, cancel) and checks status codes, key order, date and instant formats and integer types in each response. */
	public function testTheWorkflowOverHttpWithTheWireFormatsAClientDecodes(): void
	{
		$id = self::recipe();

		$empty = self::send('GET', "/api/consumption/recipes/$id/refill?as_of=2026-03-12", 'owner');
		self::assertSame(200, $empty['status']);
		self::assertSame(['unknown', 'no_fill', 'client'], [$empty['body']['status'], $empty['body']['estimate']['reason'], $empty['body']['as_of_source']]);

		$state = self::fill($id, '2026-01-01', 90);
		self::assertSame(['recipe_id', 'recipe_name', 'as_of', 'as_of_source', 'status', 'days_overdue', 'current_fill', 'estimate', 'open_order', 'settings', 'explicit_date', 'fills', 'orders'], array_keys($state));
		self::assertSame(['2026-03-18', '2026-03-11', 'fallback', 7, null], array_values($state['estimate']));
		self::assertSame(1, preg_match(self::DATE, $state['current_fill']['filled_on']), 'a fill date is YYYY-MM-DD');
		self::assertSame(1, preg_match(self::INSTANT, $state['fills'][0]['created_at']), 'an instant is RFC 3339 UTC');
		self::assertIsInt($state['current_fill']['supplied_days']);
		self::assertIsInt($state['estimate']['lead_days']);
		self::assertSame(1, preg_match(self::DATE, $state['as_of']));

		$approaching = self::send('GET', "/api/consumption/recipes/$id/refill?as_of=2026-03-12", 'owner')['body'];
		self::assertSame(['approaching', null], [$approaching['status'], $approaching['days_overdue']]);

		$settings = self::send('PUT', "/api/consumption/recipes/$id/refill?as_of=2026-03-12", 'owner', ['rule' => ['kind' => 'fixed_interval', 'parameter' => 60], 'warning_lead_days' => 3, 'explicit_reorder_date' => '2026-03-01']);
		self::assertSame(200, $settings['status'], json_encode($settings['body']));
		self::assertSame(['due', 11, 'explicit', '2026-03-01'], [$settings['body']['status'], $settings['body']['days_overdue'], $settings['body']['estimate']['source'], $settings['body']['explicit_date']['reorder_on']]);
		self::assertSame(['rule' => ['kind' => 'fixed_interval', 'parameter' => 60], 'warning_lead_days' => 3], $settings['body']['settings']);

		$order = self::send('POST', "/api/consumption/recipes/$id/refill/orders?as_of=2026-03-12", 'owner', ['ordered_on' => '2026-03-12']);
		self::assertSame(201, $order['status']);
		self::assertSame(['ordered', null], [$order['body']['status'], $order['body']['days_overdue']]);
		self::assertSame(['id', 'ordered_on', 'age_days'], array_keys($order['body']['open_order']));

		$orders = "/api/consumption/recipes/$id/refill/orders";
		$duplicate = self::send('POST', $orders, 'owner', ['ordered_on' => '2026-03-13']);
		self::assertSame(409, $duplicate['status']);
		self::assertSame(['error_message' => 'This prescription already has an open order', 'error' => 'order_open'], $duplicate['body']);
		$denied = self::send('POST', $orders, 'reader', ['ordered_on' => '2026-03-13']);
		self::assertSame(403, $denied['status']);
		self::assertSame(['error_message' => 'You do not hold the edit right on this consumption recipe', 'error' => 'right_missing'], $denied['body']);

		$orderId = $order['body']['open_order']['id'];
		$received = self::send('POST', "/api/consumption/recipes/$id/refill/orders/$orderId/receive?as_of=2026-03-14", 'owner', ['filled_on' => '2026-03-14', 'supplied_days' => 30]);
		self::assertSame(200, $received['status'], json_encode($received['body']));
		self::assertSame(['ok', '2026-03-14', '2026-05-13', 'rule:fixed_interval', null], [$received['body']['status'], $received['body']['current_fill']['filled_on'], $received['body']['estimate']['reorder_date'], $received['body']['estimate']['source'], $received['body']['open_order']],
			'the rule outlives the fill and is applied to the new one: 2026-03-14 plus 60 days');
		self::assertSame('fixed_interval', $received['body']['settings']['rule']['kind']);
		self::assertNull($received['body']['explicit_date'], 'and the explicit date does not');

		$fillId = $received['body']['current_fill']['id'];
		$voided = self::send('POST', "/api/consumption/recipes/$id/refill/fills/$fillId/void?as_of=2026-03-14", 'owner', ['reason' => 'wrong supplier']);
		self::assertSame(200, $voided['status']);
		self::assertSame('2026-01-01', $voided['body']['current_fill']['filled_on']);
		self::assertSame(1, preg_match(self::INSTANT, $voided['body']['fills'][0]['voided_at']));

		$cancel = self::send('POST', "/api/consumption/recipes/$id/refill/orders", 'owner', ['ordered_on' => '2026-03-15']);
		self::assertSame(201, $cancel['status']);
		$cancelled = self::send('POST', "/api/consumption/recipes/$id/refill/orders/" . $cancel['body']['open_order']['id'] . '/cancel', 'owner');
		self::assertSame([200, 'cancelled'], [$cancelled['status'], $cancelled['body']['orders'][0]['state']]);
	}

	public function testASecondOrderInsertedAfterTheCheckGetsTheSameConflict(): void
	{
		$id = self::recipe();
		$db = self::MigratorPdo();
		// Insert the competing row after the normal check so the real partial unique index decides.
		$db->exec(<<<'SQL'
			CREATE FUNCTION competing_order() RETURNS trigger LANGUAGE plpgsql AS $$
			BEGIN
				INSERT INTO consumption_refill_orders(recipe_id, ordered_on) VALUES (NEW.recipe_id, NEW.ordered_on);
				RETURN NEW;
			END $$;
			CREATE TRIGGER competing_order BEFORE INSERT ON consumption_refill_orders
			FOR EACH ROW WHEN (pg_trigger_depth() = 0) EXECUTE FUNCTION competing_order();
			SQL);
		try
		{
			$response = self::checkBackstopLog(
				fn () => self::send('POST', "/api/consumption/recipes/$id/refill/orders", 'owner', ['ordered_on' => '2026-03-13']),
				['operation' => 'record_refill_order', 'code' => 'VQ004']);
			self::assertSame(409, $response['status']);
			self::assertSame(['error_message' => 'This prescription already has an open order', 'error' => 'order_open'], $response['body']);
			self::assertSame(0, self::$db->query("SELECT count(*) FROM consumption_refill_orders WHERE recipe_id = $id")->fetchColumn());
		}
		finally
		{
			$db->exec('DROP TRIGGER competing_order ON consumption_refill_orders; DROP FUNCTION competing_order()');
		}
	}

	private static function checkBackstopLog(callable $request, ?array $expected): array
	{
		if (!ServerLog::IsReadable())
		{
			return $request();
		}
		[$response, $log] = ServerLog::During($request);
		preg_match_all('/Database integrity backstop fired (\{.*\})$/m', $log, $matches);
		$messages = array_map(fn (string $json) => json_decode($json, true, flags: JSON_THROW_ON_ERROR), $matches[1]);
		$requestId = $response['headers']['X-Request-Id'][0];
		self::assertSame($expected === null ? [] : [$expected + ['request_id' => $requestId]],
			array_values(array_filter($messages, fn (array $entry) => $entry['request_id'] === $requestId)));

		return $response;
	}

	public static function competingOrderStates(): array
	{
		return ['order stays open' => [true], 'order closes before the lock is released' => [false]];
	}

	public function testAnIncompatibleRefillOrderMappingFailsBeforeTheInsert(): void
	{
		$id = self::recipe();
		$db = self::MigratorPdo();
		$path = "/api/consumption/recipes/$id/refill/orders";
		$input = ['ordered_on' => '2026-03-13'];
		$sequence = 'SELECT last_value, is_called FROM consumption_refill_orders_id_seq';
		$before = $db->query($sequence)->fetch(PDO::FETCH_ASSOC);
		$db->exec("UPDATE victual_auth.error_registry SET wire_error = NULL WHERE version = 1 AND code = 'VQ004'");
		try
		{
			self::assertSame(403, self::send('POST', $path, 'reader', $input)['status']);
			$response = self::send('POST', $path, 'owner', $input);
			self::assertSame(500, $response['status']);
			self::assertSame('The database error registry is incompatible with this host', $response['body']['error_message']);
			// Sequence increments survive rollback, so this also rules out an attempted insert.
			self::assertSame($before, $db->query($sequence)->fetch(PDO::FETCH_ASSOC));
		}
		finally
		{
			$db->exec("UPDATE victual_auth.error_registry SET wire_error = 'order_open' WHERE version = 1 AND code = 'VQ004'");
		}
	}

	public function testARefillOrderWriteRollsBackOnARefusalOrInvalidResult(): void
	{
		$id = self::recipe();
		$db = self::MigratorPdo();
		$signature = 'public.record_refill_order(integer,date)';
		$original = $db->query("SELECT pg_get_functiondef('$signature'::regprocedure)")->fetchColumn();
		$invalid = ['error_message' => 'The database returned an invalid domain operation result'];
		$cases = [
			'known refusal' => ["(false, 'VQ004', '{}'::jsonb, NULL)", 409, ['error_message' => 'This prescription already has an open order', 'error' => 'order_open']],
			'other refill refusal' => ["(false, 'VQ005', '{}'::jsonb, NULL)", 500, $invalid],
			'wrong context' => ["(false, 'VQ004', '[]'::jsonb, NULL)", 500, $invalid],
			'malformed success' => ["(true, NULL, '{}'::jsonb, 'false'::jsonb)", 500, $invalid],
		];
		try
		{
			foreach ($cases as $case => [$result, $status, $body])
			{
				$db->exec("CREATE OR REPLACE FUNCTION public.record_refill_order(p_recipe_id integer, p_ordered_on date)
					RETURNS victual_auth.domain_result LANGUAGE plpgsql SECURITY INVOKER AS \$\$
					BEGIN
						INSERT INTO public.consumption_refill_orders (recipe_id, ordered_on) VALUES (p_recipe_id, p_ordered_on);
						RETURN $result::victual_auth.domain_result;
					END; \$\$");
				$response = self::send('POST', "/api/consumption/recipes/$id/refill/orders", 'owner', ['ordered_on' => '2026-03-13']);
				self::assertSame($status, $response['status'], $case);
				self::assertSame($body, $response['body'], $case);
				self::assertSame(0, self::$db->query("SELECT count(*) FROM consumption_refill_orders WHERE recipe_id = $id")->fetchColumn(), $case);
			}
		}
		finally
		{
			$db->exec($original);
		}
	}

	#[DataProvider('competingOrderStates')]
	public function testOrderRequestUsesTheCommittedStateAfterWaitingForTheRecipe(bool $open): void
	{
		$id = self::recipe();
		$db = self::$db;
		$db->beginTransaction();
		try
		{
			$db->prepare('SELECT id FROM consumption_recipes WHERE id = ? FOR UPDATE')->execute([$id]);
			$response = self::send('POST', "/api/consumption/recipes/$id/refill/orders?as_of=2026-03-13", 'editor',
				['ordered_on' => '2026-03-13'], whileRunning: function () use ($db, $id, $open)
				{
					self::waitForRecipeWaiter($db);
					$db->prepare("INSERT INTO consumption_refill_orders (recipe_id, ordered_on) VALUES (?, '2026-03-12')")->execute([$id]);
					if (!$open)
					{
						$db->prepare("UPDATE consumption_refill_orders SET state = 'cancelled', closed_at = now() WHERE recipe_id = ?")->execute([$id]);
					}
					$db->commit();
				});
		}
		finally
		{
			if ($db->inTransaction())
			{
				$db->rollBack();
			}
		}

		if ($open)
		{
			self::assertSame(409, $response['status']);
			self::assertSame(['error_message' => 'This prescription already has an open order', 'error' => 'order_open'], $response['body']);
		}
		else
		{
			self::assertSame(201, $response['status']);
			self::assertSame('2026-03-13', $response['body']['open_order']['ordered_on']);
		}
		self::assertSame($open ? [['2026-03-12', 'open']] : [['2026-03-12', 'cancelled'], ['2026-03-13', 'open']],
			$db->query("SELECT ordered_on, state FROM consumption_refill_orders WHERE recipe_id = $id ORDER BY id")->fetchAll(PDO::FETCH_NUM));
	}

	public function testAnOpenOrderIsDisclosedOnlyAfterCheckingRecipeRights(): void
	{
		$id = self::recipe();
		$path = "/api/consumption/recipes/$id/refill/orders";
		$order = ['ordered_on' => '2026-03-13'];
		self::assertSame(201, self::send('POST', $path, 'editor', $order)['status']);

		$reader = self::send('POST', $path, 'reader', $order);
		self::assertSame(403, $reader['status']);
		self::assertSame(['error_message' => 'You do not hold the edit right on this consumption recipe', 'error' => 'right_missing'], $reader['body']);

		$stranger = self::send('POST', $path, 'stranger', $order);
		self::assertSame(404, $stranger['status']);
		self::assertSame(['error_message' => 'Consumption recipe does not exist', 'error' => 'not_found'], $stranger['body']);
		self::assertSame(1, self::$db->query("SELECT count(*) FROM consumption_refill_orders WHERE recipe_id = $id")->fetchColumn());
	}

	public function testAnUnencodableRefillDetailRollsBackTheOrder(): void
	{
		$id = self::recipe();
		self::$db->prepare('UPDATE consumption_recipes SET name = ? WHERE id = ?')->execute(['Café', $id]);
		// libpq delivers the recipe name in Latin-1 to this request. JSON requires UTF-8.
		$response = self::send('POST', "/api/consumption/recipes/$id/refill/orders", 'owner', ['ordered_on' => '2026-03-13'], clientEncoding: 'LATIN1');
		self::assertSame(500, $response['status']);
		self::assertSame(['error_message' => 'The response could not be encoded as JSON'], $response['body']);
		self::assertSame(0, self::$db->query("SELECT count(*) FROM consumption_refill_orders WHERE recipe_id = $id")->fetchColumn());
	}

	public static function constraintTimings(): array
	{
		return ['insert' => ['INSERT', 'IMMEDIATE'], 'commit' => ['INSERT', 'DEFERRED'], 'cancel' => ['UPDATE', 'IMMEDIATE']];
	}

	#[DataProvider('constraintTimings')]
	public function testAnUnrelatedUniqueViolationRollsBackTheOrder(string $event, string $timing): void
	{
		$id = self::recipe();
		$path = "/api/consumption/recipes/$id/refill/orders";
		$input = ['ordered_on' => '2026-03-13'];
		if ($event === 'UPDATE')
		{
			$order = self::send('POST', $path, 'owner', $input);
			self::assertSame(201, $order['status']);
			$path .= '/' . $order['body']['open_order']['id'] . '/cancel';
			$input = null;
		}
		$db = self::MigratorPdo();
		// A cancelled row lies outside the open-order index. Only the primary key collides.
		$db->exec("CREATE FUNCTION duplicate_refill_order_id() RETURNS trigger LANGUAGE plpgsql AS \$\$
			BEGIN
				INSERT INTO consumption_refill_orders (id, recipe_id, ordered_on, state, closed_at)
				VALUES (NEW.id, NEW.recipe_id, NEW.ordered_on, 'cancelled', now());
				RETURN NULL;
			END \$\$;
			CREATE CONSTRAINT TRIGGER duplicate_refill_order_id AFTER $event ON consumption_refill_orders
			DEFERRABLE INITIALLY $timing FOR EACH ROW EXECUTE FUNCTION duplicate_refill_order_id()");
		try
		{
			$response = self::send('POST', $path, 'owner', $input);
			self::assertSame(400, $response['status']);
			self::assertSame(['error_message' => 'The database rejected this request - check that every value it carries suits the field it is for'], $response['body']);
			self::assertSame($event === 'UPDATE' ? ['open'] : [],
				self::$db->query("SELECT state FROM consumption_refill_orders WHERE recipe_id = $id")->fetchAll(PDO::FETCH_COLUMN));
		}
		finally
		{
			$db->exec('DROP TRIGGER duplicate_refill_order_id ON consumption_refill_orders; DROP FUNCTION duplicate_refill_order_id()');
		}
	}

	public function testReplacingALiveDateThatBelongsToAnOlderFill(): void
	{
		$id = self::recipe();
		$older = self::fill($id)['current_fill']['id'];
		$current = self::fill($id, '2026-02-01')['current_fill']['id'];
		$path = "/api/consumption/recipes/$id/refill?as_of=2026-03-01";
		// A direct writer attached its date to the previous fill after the new fill arrived.
		self::$db->prepare("INSERT INTO consumption_refill_dates (recipe_id, fill_id, reorder_on) VALUES (?, ?, '2026-03-10')")
			->execute([$id, $older]);
		$before = self::send('GET', $path, 'owner');
		self::assertSame(200, $before['status']);
		self::assertNull($before['body']['explicit_date']);
		$response = self::send('PUT', $path, 'owner', ['explicit_reorder_date' => '2026-03-20']);
		self::assertSame(200, $response['status']);
		self::assertSame($current, $response['body']['explicit_date']['fill_id']);
		self::assertSame([[$older, 'replaced'], [$current, null]],
			self::$db->query("SELECT fill_id, ended_reason FROM consumption_refill_dates WHERE recipe_id = $id ORDER BY id")->fetchAll(PDO::FETCH_NUM));
	}

	private static function waitForRecipeWaiter(PDO $db): void
	{
		$deadline = microtime(true) + 10;
		while (!$db->query('SELECT EXISTS (SELECT FROM pg_locks WHERE NOT granted AND pg_backend_pid() = ANY(pg_blocking_pids(pid)))')->fetchColumn())
		{
			if (microtime(true) >= $deadline)
			{
				self::fail('The request did not queue behind the held recipe');
			}
			usleep(20000);
		}
	}

	public static function dateEdits(): array
	{
		return ['replace' => ['2026-03-20'], 'clear' => [null]];
	}

	#[DataProvider('dateEdits')]
	public function testAnExplicitDateEditAppliesToTheWinnerAfterTheRecipeLock(?string $reorderOn): void
	{
		$id = self::recipe();
		$fill = self::fill($id)['current_fill']['id'];
		$db = self::$db;
		$db->beginTransaction();
		try
		{
			$db->prepare('SELECT id FROM consumption_recipes WHERE id = ? FOR UPDATE')->execute([$id]);
			$response = self::send('PUT', "/api/consumption/recipes/$id/refill?as_of=2026-03-01", 'editor',
				['explicit_reorder_date' => $reorderOn], whileRunning: function () use ($db, $id, $fill)
				{
					self::waitForRecipeWaiter($db);
					$db->prepare("INSERT INTO consumption_refill_dates (recipe_id, fill_id, reorder_on) VALUES (?, ?, '2026-03-10')")
						->execute([$id, $fill]);
					$db->commit();
				});
		}
		finally
		{
			if ($db->inTransaction())
			{
				$db->rollBack();
			}
		}

		self::assertSame(200, $response['status']);
		$history = $db->query("SELECT reorder_on, ended_reason FROM consumption_refill_dates WHERE recipe_id = $id ORDER BY id")->fetchAll(PDO::FETCH_NUM);
		if ($reorderOn === null)
		{
			self::assertNull($response['body']['explicit_date']);
			self::assertSame([['2026-03-10', 'cleared']], $history);
		}
		else
		{
			self::assertSame($reorderOn, $response['body']['explicit_date']['reorder_on']);
			self::assertSame($fill, $response['body']['explicit_date']['fill_id']);
			self::assertSame([['2026-03-10', 'replaced'], [$reorderOn, null]], $history);
		}
	}

	public static function dateConflicts(): array
	{
		return ['previous date stays live' => [true], 'competing date arrives during insert' => [false]];
	}

	#[DataProvider('dateConflicts')]
	public function testAConflictReplacingAnExplicitDateRollsBackTheSettingsChange(bool $keepOld): void
	{
		$id = self::recipe();
		self::fill($id);
		$path = "/api/consumption/recipes/$id/refill?as_of=2026-03-01";
		$before = self::send('PUT', $path, 'owner', ['explicit_reorder_date' => '2026-03-10', 'warning_lead_days' => 3]);
		self::assertSame(200, $before['status']);
		$db = self::MigratorPdo();
		$db->exec($keepOld ? <<<'SQL'
			CREATE FUNCTION keep_refill_date_live() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN RETURN NULL; END $$;
			CREATE TRIGGER keep_refill_date_live BEFORE UPDATE ON consumption_refill_dates
			FOR EACH ROW EXECUTE FUNCTION keep_refill_date_live();
			SQL : <<<'SQL'
			CREATE FUNCTION keep_refill_date_live() RETURNS trigger LANGUAGE plpgsql AS $$
			BEGIN
				INSERT INTO consumption_refill_dates (recipe_id, fill_id, reorder_on) VALUES (NEW.recipe_id, NEW.fill_id, NEW.reorder_on);
				RETURN NEW;
			END $$;
			CREATE TRIGGER keep_refill_date_live BEFORE INSERT ON consumption_refill_dates
			FOR EACH ROW WHEN (pg_trigger_depth() = 0) EXECUTE FUNCTION keep_refill_date_live();
			SQL);
		try
		{
			$changes = ['explicit_reorder_date' => '2026-03-20', 'warning_lead_days' => 9];
			$reader = self::send('PUT', $path, 'reader', $changes);
			self::assertSame(403, $reader['status']);
			self::assertSame('right_missing', $reader['body']['error']);
			$early = self::send('PUT', $path, 'owner', ['explicit_reorder_date' => '2025-12-31'] + $changes);
			self::assertSame(422, $early['status']);
			self::assertSame(['error_message' => 'The explicit reorder date cannot be earlier than the fill it is entered for', 'error' => 'date_before_fill'], $early['body']);
			$response = self::checkBackstopLog(fn () => self::send('PUT', $path, 'owner', $changes),
				$keepOld ? null : ['operation' => 'replace_refill_date', 'code' => 'VQ005']);
			self::assertSame(409, $response['status']);
			self::assertSame(['error_message' => 'The explicit reorder date was changed by another request; try again', 'error' => 'conflict'], $response['body']);
			self::assertSame($before['body'], self::send('GET', $path, 'owner')['body']);
		}
		finally
		{
			$db->exec('DROP TRIGGER keep_refill_date_live ON consumption_refill_dates; DROP FUNCTION keep_refill_date_live()');
		}
	}

	public static function dateConstraintTimings(): array
	{
		return ['insert' => ['IMMEDIATE'], 'commit' => ['DEFERRED']];
	}

	public function testARefillDateRejectsAMappingFromAnotherRegistryVersion(): void
	{
		$id = self::recipe();
		self::fill($id);
		$path = "/api/consumption/recipes/$id/refill?as_of=2026-03-01";
		$before = self::send('PUT', $path, 'owner', ['explicit_reorder_date' => '2026-03-10', 'warning_lead_days' => 3]);
		self::assertSame(200, $before['status']);
		$changes = ['explicit_reorder_date' => '2026-03-20', 'warning_lead_days' => 9];
		$db = self::MigratorPdo();
		$sequence = 'SELECT last_value, is_called FROM consumption_refill_dates_id_seq';
		$beforeSequence = $db->query($sequence)->fetch(PDO::FETCH_ASSOC);
		$db->exec("INSERT INTO victual_auth.error_registry_versions VALUES (98705);
			UPDATE victual_auth.error_registry SET version = 98705 WHERE version = 1 AND code = 'VQ005'");
		try
		{
			self::assertSame(403, self::send('PUT', $path, 'reader', $changes)['status']);
			$response = self::send('PUT', $path, 'owner', $changes);
			self::assertSame(500, $response['status']);
			self::assertSame('The database error registry is incompatible with this host', $response['body']['error_message']);
			self::assertSame($beforeSequence, $db->query($sequence)->fetch(PDO::FETCH_ASSOC));
			self::assertSame($before['body'], self::send('GET', $path, 'owner')['body']);
		}
		finally
		{
			$db->exec("UPDATE victual_auth.error_registry SET version = 1 WHERE version = 98705 AND code = 'VQ005';
				DELETE FROM victual_auth.error_registry_versions WHERE version = 98705");
		}
	}

	public function testARefillDateWriteRollsBackOnARefusalOrMalformedResult(): void
	{
		$id = self::recipe();
		self::fill($id);
		$path = "/api/consumption/recipes/$id/refill?as_of=2026-03-01";
		$before = self::send('PUT', $path, 'owner', ['explicit_reorder_date' => '2026-03-10', 'warning_lead_days' => 3]);
		self::assertSame(200, $before['status']);
		$db = self::MigratorPdo();
		$original = $db->query("SELECT pg_get_functiondef('public.replace_refill_date(integer,integer,date)'::regprocedure)")->fetchColumn();
		$invalid = ['error_message' => 'The database returned an invalid domain operation result'];
		$cases = [
			'known refusal' => ["(false, 'VQ005', '{}'::jsonb, NULL)", 409, ['error_message' => 'The explicit reorder date was changed by another request; try again', 'error' => 'conflict']],
			'other refill refusal' => ["(false, 'VQ004', '{}'::jsonb, NULL)", 500, $invalid],
			'wrong context' => ["(false, 'VQ005', '[]'::jsonb, NULL)", 500, $invalid],
			'malformed success' => ["(true, NULL, '{}'::jsonb, 'null'::jsonb)", 500, $invalid],
		];
		try
		{
			foreach ($cases as $case => [$result, $status, $body])
			{
				$db->exec("CREATE OR REPLACE FUNCTION public.replace_refill_date(p_recipe_id integer, p_fill_id integer, p_reorder_on date)
					RETURNS victual_auth.domain_result LANGUAGE plpgsql SECURITY INVOKER AS \$\$
					BEGIN
						UPDATE public.consumption_refill_dates SET ended_at = now(), ended_reason = 'cleared' WHERE recipe_id = p_recipe_id AND ended_at IS NULL;
						RETURN $result::victual_auth.domain_result;
					END; \$\$");
				$response = self::send('PUT', $path, 'owner', ['explicit_reorder_date' => null, 'warning_lead_days' => 9]);
				self::assertSame($status, $response['status'], $case);
				self::assertSame($body, $response['body'], $case);
				self::assertSame($before['body'], self::send('GET', $path, 'owner')['body'], $case);
			}
		}
		finally
		{
			$db->exec($original);
		}
	}

	#[DataProvider('dateConstraintTimings')]
	public function testAnUnrelatedUniqueViolationRollsBackTheExplicitDateAndLead(string $timing): void
	{
		$id = self::recipe();
		self::fill($id);
		$path = "/api/consumption/recipes/$id/refill?as_of=2026-03-01";
		$before = self::send('PUT', $path, 'owner', ['explicit_reorder_date' => '2026-03-10', 'warning_lead_days' => 3]);
		self::assertSame(200, $before['status']);
		$db = self::MigratorPdo();
		// An ended date is outside the live-date index. Only the primary key collides.
		$db->exec("CREATE FUNCTION duplicate_refill_date_id() RETURNS trigger LANGUAGE plpgsql AS \$\$
			BEGIN
				INSERT INTO consumption_refill_dates (id, recipe_id, fill_id, reorder_on, ended_at, ended_reason)
				VALUES (NEW.id, NEW.recipe_id, NEW.fill_id, NEW.reorder_on, now(), 'cleared');
				RETURN NULL;
			END \$\$;
			CREATE CONSTRAINT TRIGGER duplicate_refill_date_id AFTER INSERT ON consumption_refill_dates
			DEFERRABLE INITIALLY $timing FOR EACH ROW EXECUTE FUNCTION duplicate_refill_date_id()");
		try
		{
			$response = self::send('PUT', $path, 'owner', ['explicit_reorder_date' => '2026-03-20', 'warning_lead_days' => 9]);
			self::assertSame(400, $response['status']);
			self::assertSame(['error_message' => 'The database rejected this request - check that every value it carries suits the field it is for'], $response['body']);
			self::assertSame($before['body'], self::send('GET', $path, 'owner')['body']);
			self::assertSame(1, $db->query("SELECT count(*) FROM consumption_refill_dates WHERE recipe_id = $id")->fetchColumn());
		}
		finally
		{
			$db->exec('DROP TRIGGER duplicate_refill_date_id ON consumption_refill_dates; DROP FUNCTION duplicate_refill_date_id()');
		}
	}

	/** Checks the shapes of the refill list and notices, that acknowledging a notice is idempotent and per user, and the 400 and 404 answers for bad or unreachable notice keys. */
	public function testListsNoticesAndAcknowledgementOverHttp(): void
	{
		$id = self::recipe();
		self::fill($id, '2026-01-01', 90);

		$list = self::send('GET', '/api/refills?as_of=2026-03-12', 'owner');
		self::assertSame(200, $list['status']);
		self::assertSame(['as_of', 'as_of_source', 'refills'], array_keys($list['body']));
		$mine = array_values(array_filter($list['body']['refills'], fn($refill) => $refill['recipe_id'] === $id))[0];
		self::assertSame(['recipe_id', 'recipe_name', 'as_of', 'as_of_source', 'status', 'days_overdue', 'current_fill', 'estimate', 'open_order'], array_keys($mine), 'the list carries the summary, not the history');
		self::assertSame('approaching', $mine['status']);

		$notices = self::send('GET', '/api/refills/notices?as_of=2026-03-12', 'owner');
		self::assertSame(['as_of', 'as_of_source', 'notices'], array_keys($notices['body']));
		$notice = array_values(array_filter($notices['body']['notices'], fn($n) => $n['recipe_id'] === $id))[0];
		self::assertSame(['key', 'kind', 'recipe_id', 'recipe_name', 'reorder_date', 'warning_date', 'days_overdue', 'source', 'text'], array_keys($notice));
		self::assertSame([$id . ':approaching:2026-03-18', 'approaching', 'fallback'], [$notice['key'], $notice['kind'], $notice['source']]);

		$ack = self::send('POST', '/api/refills/notices/ack', 'owner', ['notice_key' => $notice['key']]);
		$again = self::send('POST', '/api/refills/notices/ack', 'owner', ['notice_key' => $notice['key']]);
		self::assertSame([200, 200], [$ack['status'], $again['status']]);
		self::assertSame($ack['body'], $again['body']);
		self::assertSame(1, preg_match(self::INSTANT, $ack['body']['acknowledged_at']));
		self::assertSame([], array_values(array_filter(self::send('GET', '/api/refills/notices?as_of=2026-03-12', 'owner')['body']['notices'], fn($n) => $n['recipe_id'] === $id)));

		$other = array_values(array_filter(self::send('GET', '/api/refills/notices?as_of=2026-03-12', 'editor')['body']['notices'], fn($n) => $n['recipe_id'] === $id));
		self::assertCount(1, $other, "the editor's notice is not acknowledged by the owner");

		self::assertSame(400, self::send('POST', '/api/refills/notices/ack', 'owner', ['notice_key' => 'not-a-real-key'])['status']);
		self::assertSame('invalid_notice_key', self::send('POST', '/api/refills/notices/ack', 'owner', ['notice_key' => 'not-a-real-key'])['body']['error']);
		self::assertSame(400, self::send('POST', '/api/refills/notices/ack', 'owner', [])['status']);
		self::assertSame(404, self::send('POST', '/api/refills/notices/ack', 'stranger', ['notice_key' => $notice['key']])['status']);
		self::assertSame(404, self::send('POST', '/api/refills/notices/ack', 'owner', ['notice_key' => '987654:due:2026-03-18'])['status']);
	}

	/** A read share reads but cannot write (403 right_missing), an edit share writes, and each invalid input is refused with its documented error code without recording a fill. */
	public function testStatusCodesForRightsValidationAndConflicts(): void
	{
		$id = self::recipe();
		self::fill($id);

		self::assertSame(200, self::send('GET', "/api/consumption/recipes/$id/refill", 'reader')['status'], 'a read share reads');
		self::assertSame(403, self::send('POST', "/api/consumption/recipes/$id/refill/fills", 'reader', ['filled_on' => '2026-02-01'])['status']);
		self::assertSame('right_missing', self::send('POST', "/api/consumption/recipes/$id/refill/fills", 'reader', ['filled_on' => '2026-02-01'])['body']['error']);
		self::assertSame(201, self::send('POST', "/api/consumption/recipes/$id/refill/fills", 'editor', ['filled_on' => '2026-02-01', 'supplied_days' => 30])['status'], 'an edit share writes');

		foreach ([
			['POST', "/api/consumption/recipes/$id/refill/fills", ['supplied_days' => 30], 'date_required'],
			['POST', "/api/consumption/recipes/$id/refill/fills", ['filled_on' => '2026-02-01', 'supplied_days' => '30'], 'invalid_supplied_days'],
			['POST', "/api/consumption/recipes/$id/refill/fills", ['filled_on' => '2026-02-01', 'supplied_days' => 731], 'invalid_supplied_days'],
			['POST', "/api/consumption/recipes/$id/refill/fills", ['filled_on' => '2026-02-30', 'supplied_days' => 30], 'invalid_date'],
			['PUT', "/api/consumption/recipes/$id/refill", ['warning_lead_days' => 61], 'invalid_lead'],
			['PUT', "/api/consumption/recipes/$id/refill", ['warning_lead_days' => -1], 'invalid_lead'],
			['PUT', "/api/consumption/recipes/$id/refill", ['warning_lead_days' => '7'], 'invalid_lead'],
			['PUT', "/api/consumption/recipes/$id/refill", ['rule' => ['kind' => 'fraction_elapsed', 'parameter' => 100]], 'invalid_rule'],
			['PUT', "/api/consumption/recipes/$id/refill", ['explicit_reorder_date' => '2025-12-31'], 'date_before_fill'],
			['PUT', "/api/consumption/recipes/$id/refill", ['colour' => 'red'], 'unknown_field'],
			['POST', "/api/consumption/recipes/$id/refill/orders", [], 'date_required'],
			['POST', "/api/consumption/recipes/$id/refill/fills/987654/void", ['reason' => 'x'], 'fill_not_found'],
			['POST', "/api/consumption/recipes/$id/refill/orders/987654/cancel", [], 'order_not_found'],
		] as [$method, $path, $body, $error])
		{
			$response = self::send($method, $path, 'owner', $body);
			self::assertContains($response['status'], [404, 422], "$method $path");
			self::assertSame($error, $response['body']['error'], "$method $path " . json_encode($body));
			self::assertArrayHasKey('error_message', $response['body']);
		}

		self::assertSame(422, self::send('GET', "/api/consumption/recipes/$id/refill?as_of=2026-02-30", 'owner')['status']);
		self::assertSame('invalid_as_of', self::send('GET', "/api/consumption/recipes/$id/refill?as_of=tomorrow", 'owner')['body']['error']);
		self::assertCount(2, self::send('GET', "/api/consumption/recipes/$id/refill", 'owner')['body']['fills'], 'no refused request recorded a fill');
	}

	/** A JSON list or form body is refused with 400 invalid_request, an integer supplied_days is accepted, and a fractional one is refused with 422. */
	public function testTheBodyMustBeAJsonObjectAndNumbersStayNumbers(): void
	{
		$id = self::recipe();

		$list = self::send('POST', "/api/consumption/recipes/$id/refill/fills", 'owner', null, '[1,2]');
		self::assertSame([400, 'invalid_request'], [$list['status'], $list['body']['error']]);
		$form = self::send('POST', "/api/consumption/recipes/$id/refill/fills", 'owner', null, 'filled_on=2026-01-01', 'application/x-www-form-urlencoded');
		self::assertSame([400, 'invalid_request'], [$form['status'], $form['body']['error']]);

		$typed = self::send('POST', "/api/consumption/recipes/$id/refill/fills", 'owner', null, '{"filled_on":"2026-01-01","supplied_days":90}');
		self::assertSame(201, $typed['status'], json_encode($typed['body']));
		self::assertSame(90, $typed['body']['current_fill']['supplied_days']);
		$float = self::send('POST', "/api/consumption/recipes/$id/refill/fills", 'owner', null, '{"filled_on":"2026-01-02","supplied_days":90.0}');
		self::assertSame(422, $float['status'], 'a JSON number with a fraction part is not an integer');
	}

	/** A note and a void reason containing markup and control characters are returned unchanged in a response typed application/json. */
	public function testAHostileNoteAndReasonComeBackAsInertJsonText(): void
	{
		$id = self::recipe();
		$hostile = '</script><script>alert(1)</script> \u0000 "quote" \'single\' <img src=x onerror=alert(1)>';
		$state = self::send('POST', "/api/consumption/recipes/$id/refill/fills", 'owner', ['filled_on' => '2026-01-01', 'supplied_days' => 30, 'note' => $hostile]);

		self::assertSame(201, $state['status']);
		self::assertSame($hostile, $state['body']['fills'][0]['note']);
		$void = self::send('POST', "/api/consumption/recipes/$id/refill/fills/" . $state['body']['current_fill']['id'] . '/void', 'owner', ['reason' => $hostile]);
		self::assertSame($hostile, $void['body']['fills'][0]['void_reason']);
		$types = array_change_key_case($void['headers'], CASE_LOWER)['content-type'] ?? [];
		self::assertStringContainsString('application/json', implode(',', $types), 'the answer is typed JSON, so no browser renders the stored text as markup');
	}

	/** A read-only key can read the refill state and notices, gets 403 on every write route, and records no fill. */
	public function testAReadOnlyKeyReadsAndCannotWrite(): void
	{
		$id = self::recipe();
		self::fill($id);

		self::assertSame(200, self::send('GET', "/api/consumption/recipes/$id/refill", 'readonly')['status']);
		self::assertSame(200, self::send('GET', '/api/refills/notices', 'readonly')['status']);
		foreach ($this->allRoutes($id, 1) as [$method, $path, $body])
		{
			if ($method === 'GET')
			{
				continue;
			}
			self::assertSame(403, self::send($method, $path, 'readonly', $body)['status'], "$method $path with a read-only key");
		}
		self::assertSame(1, (int)self::$db->query("SELECT count(*) FROM consumption_refill_fills WHERE recipe_id = $id")->fetchColumn());
	}

	/** The refill_warning_lead_days user setting rejects values outside 0 to 60 with 422 and stores nothing; valid values change only that user's lead, and deleting the setting restores the default of 7. */
	public function testTheWarningLeadSettingIsRefusedOutsideZeroToSixtyAndMovesTheLead(): void
	{
		$id = self::recipe();
		self::fill($id, '2026-01-01', 90);

		foreach ([61, -1, 'seven', '7.5', ''] as $value)
		{
			$response = self::send('PUT', '/api/user/settings/refill_warning_lead_days', 'owner', ['value' => $value]);
			self::assertSame(422, $response['status'], json_encode($value));
			self::assertSame('invalid_lead', $response['body']['error']);
		}
		self::assertSame(7, self::send('GET', "/api/consumption/recipes/$id/refill?as_of=2026-03-01", 'owner')['body']['estimate']['lead_days'], 'a refused value stored nothing');

		self::assertSame(204, self::send('PUT', '/api/user/settings/refill_warning_lead_days', 'owner', ['value' => 14])['status']);
		self::assertSame(14, self::send('GET', "/api/consumption/recipes/$id/refill?as_of=2026-03-01", 'owner')['body']['estimate']['lead_days']);
		self::assertSame(7, self::send('GET', "/api/consumption/recipes/$id/refill?as_of=2026-03-01", 'reader')['body']['estimate']['lead_days'], "another user's lead is their own");
		self::assertSame(204, self::send('PUT', '/api/user/settings/refill_warning_lead_days', 'owner', ['value' => '0'])['status']);
		self::assertSame(0, self::send('GET', "/api/consumption/recipes/$id/refill?as_of=2026-03-01", 'owner')['body']['estimate']['lead_days']);

		self::assertSame(204, self::send('DELETE', '/api/user/settings/refill_warning_lead_days', 'owner')['status']);
		self::assertSame(7, self::send('GET', "/api/consumption/recipes/$id/refill?as_of=2026-03-01", 'owner')['body']['estimate']['lead_days']);
		self::assertSame(7, self::send('GET', '/api/user/settings/refill_warning_lead_days', 'owner')['body']['value'], 'the configured default is listed');
	}

	/** Out-of-range ids give 404, unknown body fields and malformed as_of values give 422, none of them record anything, and a zero-padded notice key is acknowledged under its canonical form. */
	public function testPathIdsBodyFieldsAndAsOfThatNameNothingAreRefusedInsteadOfBeingDropped(): void
	{
		$id = self::recipe();
		self::fill($id);

		foreach (["/api/consumption/recipes/99999999999/refill"] as $path)
		{
			$response = self::send('GET', $path, 'owner');
			self::assertSame([404, 'not_found'], [$response['status'], $response['body']['error']], $path);
		}
		self::assertSame(404, self::send('POST', "/api/consumption/recipes/$id/refill/fills/99999999999/void", 'owner', ['reason' => 'x'])['status']);
		self::assertSame(404, self::send('POST', "/api/consumption/recipes/$id/refill/orders/99999999999/cancel", 'owner')['status']);

		$typo = self::send('POST', "/api/consumption/recipes/$id/refill/fills", 'owner', ['filled_on' => '2026-02-01', 'supplied_day' => 30]);
		self::assertSame([422, 'unknown_field'], [$typo['status'], $typo['body']['error']], 'a misspelled field is not recorded as a fill with no supply');
		self::assertSame(422, self::send('POST', "/api/consumption/recipes/$id/refill/orders", 'owner', ['ordered_on' => '2026-02-01', 'x' => 1])['status']);
		self::assertSame(422, self::send('POST', "/api/consumption/recipes/$id/refill/fills/1/void", 'owner', ['reason' => 'x', 'y' => 1])['status']);
		self::assertSame(422, self::send('POST', '/api/refills/notices/ack', 'owner', ['notice_key' => "$id:due:2026-03-18", 'z' => 1])['status']);
		self::assertCount(1, self::send('GET', "/api/consumption/recipes/$id/refill?as_of=2026-03-01", 'owner')['body']['fills'], 'none of them recorded anything');

		foreach (['as_of=', 'as_of[]=2026-03-01'] as $query)
		{
			$response = self::send('GET', "/api/consumption/recipes/$id/refill?$query", 'owner');
			self::assertSame([422, 'invalid_as_of'], [$response['status'], $response['body']['error']], $query);
		}

		$ack = self::send('POST', '/api/refills/notices/ack', 'owner', ['notice_key' => "000$id:due:2026-03-18"]);
		self::assertSame("$id:due:2026-03-18", $ack['body']['notice_key'], 'the answer is the canonical key');
	}

	/** Without as_of the server uses the current UTC date and reports as_of_source server_utc on the state, list and notices responses. */
	public function testWithoutAsOfTheUtcDateIsUsedAndSaid(): void
	{
		$id = self::recipe();
		self::fill($id);

		$before = gmdate('Y-m-d');
		$state = self::send('GET', "/api/consumption/recipes/$id/refill", 'owner')['body'];
		$after = gmdate('Y-m-d');

		self::assertSame('server_utc', $state['as_of_source']);
		self::assertContains($state['as_of'], [$before, $after]);
		self::assertSame('server_utc', self::send('GET', '/api/refills', 'owner')['body']['as_of_source']);
		self::assertSame('server_utc', self::send('GET', '/api/refills/notices', 'owner')['body']['as_of_source']);
	}
}
