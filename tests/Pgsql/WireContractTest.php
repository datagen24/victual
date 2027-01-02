<?php

namespace Victual\Tests\Pgsql;

use PDO;
use Victual\Services\ApiKeyService;
use Victual\Services\Time\Instant;
use Victual\Services\WireBooleans;
use Victual\Tests\Support\PgsqlSchemaTestCase;
use Victual\Tests\Support\Subprocess;

/**
 * The five wire defects the first-party Swift client (ADR-0024) found, issues #229 to #233.
 * Tier 1 per ADR-0025: the request half runs through the whole middleware stack in
 * production mode, the document half reads victual.openapi.json.
 *
 *   #229 A Content-Type carrying a charset parameter is a JSON body, and is accepted on
 *        every write. The literal string comparison it replaces refused every request from
 *        any client whose HTTP stack appends one.
 *   #230 The eleven properties documented `type: boolean` are true/false on the wire, and
 *        the flags documented `type: integer` beside them - `undone` in the same stock_log
 *        row - are still integers. Checked as (schema, property) pairs on both sides, so
 *        that a documented boolean with nothing converting it and a conversion with no
 *        response behind it are both failures.
 *   #231 No field is typed `format: date-time` unless it really is RFC 3339, and the one
 *        that is stays. The renderings ADR-0027 decision 2 excepts - time_utc's UTC, that
 *        one RFC 3339 field, and the label surface's TIMESTAMPTZ values - are asserted to
 *        still be exceptions.
 *   #232 The GET /objects/{entity} union has a member for each entity it describes. All
 *        fifty-seven listable entities are measured against every member of both unions,
 *        the list's and the single read's, and (issue #648) the only member an entity
 *        satisfies that is not its own is one of two documented superset overlaps. The
 *        unions are anyOf with a machine-readable entity-to-member map.
 *   #233 GET /user's 200 is an array of UserDto, which is what it returns.
 *
 * And, from the same family, ADR-0028: the three write routes that take a timestamp
 * (tracked_time on chore execution and battery charge, done_time on task completion)
 * accept the renderings their schema documents, refuse what they cannot read, and never
 * answer a value they could not use by booking the current time instead.
 *
 * Every request is its own process (tests/Pgsql/request-subprocess-helper.php): the
 * authentication middleware define()s the acting user, and PHP cannot redefine a constant.
 */
class WireContractTest extends PgsqlSchemaTestCase
{
	/** A retired label's code: the uid CHECK is ^[0-9A-F][0-9A-HJKMNP-TV-Z]{12}$. */
	private const RETIRED_LABEL_UID = 'ABCDEFGHJKMNP';

	private static PDO $db;
	private static string $key;

	/** A caller with MASTER_DATA_EDIT and not ADMIN, for the one gate that tells them apart. */
	private static string $masterDataKey;

	/** A zone with a one-hour spring-forward gap, for the cases UTC structurally cannot reach. */
	private const DST_ZONE = 'America/New_York';

	/** @var array<string,mixed>|null victual.openapi.json, decoded once */
	private static ?array $spec = null;

	/**
	 * Creates an administrator and a master-data-edit user with API keys, then seeds the fixture rows the tests read.
	 */
	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();

		self::$db = self::Pdo();

		self::$db->exec("INSERT INTO users(id, username, password) VALUES (9500, 'wire-contract', 'fixture')");
		self::$db->exec('INSERT INTO user_permissions (user_id, permission_id) '
			. "SELECT 9500, id FROM permission_hierarchy WHERE name = 'ADMIN'");

		self::$key = bin2hex(random_bytes(25));
		$stmt = self::$db->prepare('INSERT INTO api_keys (api_key, key_hint, user_id, expires, key_type) '
			. "VALUES (?, ?, 9500, now() + interval '30 days', ?)");
		$stmt->execute([
			ApiKeyService::HashKey(self::$key),
			substr(self::$key, -4),
			ApiKeyService::API_KEY_TYPE_DEFAULT
		]);

		// MASTER_DATA_EDIT includes task category writes, but no definition writes.
		self::$db->exec("INSERT INTO users(id, username, password) VALUES (9501, 'wire-contract-master-data', 'fixture')");
		self::$db->exec('INSERT INTO user_permissions (user_id, permission_id) '
			. "SELECT 9501, id FROM permission_hierarchy WHERE name = 'MASTER_DATA_EDIT'");
		self::$masterDataKey = self::issueKey(9501);

		self::seedFixtures();
	}

	/** Issues a default-type API key for the given user and returns its plaintext. */
	private static function issueKey(int $userId): string
	{
		$key = bin2hex(random_bytes(25));
		$statement = self::$db->prepare('INSERT INTO api_keys (api_key, key_hint, user_id, expires, key_type) '
			. "VALUES (?, ?, ?, now() + interval '30 days', ?)");
		$statement->execute([
			ApiKeyService::HashKey($key),
			substr($key, -4),
			$userId,
			ApiKeyService::API_KEY_TYPE_DEFAULT
		]);

		return $key;
	}

	/**
	 * One of each thing the eleven documented-boolean properties are reachable through: a
	 * product with a stock entry (stock_current.is_aggregated_amount), a ledger row
	 * (stock_log.spoiled, and undone beside it), a chore (chores.track_date_only/rollover
	 * and chores_current.is_rescheduled/is_reassigned) and a userfield
	 * (userfields.show_as_column_in_tables/input_required).
	 *
	 * Written as SQL rather than through the booking API because what is under test is the
	 * rendering of a row, not the booking that produced it - and a booking would need the
	 * whole purchase path to be exercised to reach one column.
	 */
	private static function seedFixtures(): void
	{
		self::$db->exec("INSERT INTO quantity_units (id, name, name_plural) VALUES (9500, 'WirePiece', 'WirePieces')");
		self::$db->exec("INSERT INTO locations (id, name) VALUES (9500, 'WireShelf')");
		self::$db->exec('INSERT INTO products (id, name, location_id, qu_id_purchase, qu_id_stock) '
			. "VALUES (9500, 'WireProduct', 9500, 9500, 9500)");
		self::$db->exec("INSERT INTO stock (id, product_id, amount, stock_id, location_id) VALUES (9500, 9500, 3, 'wire-stock-1', 9500)");

		// Two ledger rows of one transaction, one spoiled and one not, so that a coercion
		// that ignored the value and answered a constant would still fail.
		self::$db->exec('INSERT INTO stock_log (id, product_id, amount, spoiled, stock_id, transaction_type, transaction_id, user_id) VALUES '
			. "(9500, 9500, -1, 1, 'wire-stock-1', 'consume', 'wire-transaction', 9500), "
			. "(9501, 9500, -1, 0, 'wire-stock-1', 'consume', 'wire-transaction', 9500)");

		self::$db->exec('INSERT INTO chores (id, name, period_type, period_days, start_date, track_date_only, rollover) '
			. "VALUES (9500, 'WireChore', 'daily', 1, '2026-01-01 08:00:00', 1, 0), "
			// 9500 is track_date_only, and ChoresService::TrackChore() truncates an execution
			// of one of those to midnight - so the ADR-0028 cases, which are about what the
			// route did with the caller's time of day, need a chore that keeps one.
			. "(9501, 'WireChoreTimed', 'daily', 1, '2026-01-01 08:00:00', 0, 0)");

		self::$db->exec('INSERT INTO userfields (id, entity, name, caption, type, show_as_column_in_tables, input_required) '
			. "VALUES (9500, 'products', 'wire_field', 'Wire field', 'text', 1, 0)");

		// A two-level product group, so product_groups_resolved has rows. The resolved view
		// is empty until something is nested, and an empty relation is measured off its
		// columns rather than off a response - which is the one thing
		// testTheServedSchemasAreAnsweredByTheGenericEntityRoute() must not do.
		self::$db->exec("INSERT INTO product_groups (id, name) VALUES (9500, 'WireSpices')");
		self::$db->exec('INSERT INTO product_groups (id, name, parent_product_group_id) '
			. "VALUES (9501, 'WireGarlic', 9500)");

		// A recipe with one position, so that recipes_resolved and recipes_pos_resolved
		// answer a row each - the two shapes WireBooleans converts that had no response
		// assertion behind them, which CONVERSION_COVERAGE below requires of every shape.
		self::$db->exec('INSERT INTO recipes (id, name, base_servings, desired_servings, type) '
			. "VALUES (9500, 'WireRecipe', 1, 1, 'normal')");
		self::$db->exec('INSERT INTO recipes_pos (id, recipe_id, product_id, amount, qu_id) '
			. 'VALUES (9500, 9500, 9500, 1, 9500)');

		// A shopping list row, so that both shopping_list and uihelper_shopping_list answer
		// one - the pair ADR-0027 records as indistinguishable by required properties.
		self::$db->exec('INSERT INTO shopping_lists (id, name) '
			. "VALUES (9500, 'WireShoppingList')");
		self::$db->exec('INSERT INTO shopping_list (id, product_id, shopping_list_id, amount, qu_id) '
			. 'VALUES (9500, 9500, 9500, 2, 9500)');

		// A retired label, whose retired_at is a TIMESTAMPTZ carrying fractional seconds and a
		// non-UTC offset - the rendering ADR-0027 decision 2 excepts. Written with both so that
		// a response reduced to the local rendering could not pass by accident.
		self::$db->exec('INSERT INTO labels (uid, kind, target_id, retired_at, retirement_snapshot) '
			. "VALUES ('" . self::RETIRED_LABEL_UID . "', 'location', NULL, "
			. "TIMESTAMPTZ '2026-03-04 05:06:07.891011-05', "
			. '\'{"id": 9501, "name": "WireRetiredShelf"}\'::jsonb)');

		// One battery for the charge route. Tasks that a test *completes* are made per test
		// (freshTask()), because "was this one marked done?" has no answer on a task an
		// earlier test completed - but one standing task is seeded here so that a test
		// merely *reading* tasks has a row of its own. Without it
		// testTheServedSchemasAreAnsweredByTheGenericEntityRoute() passed only on rows the
		// #229 cases happened to leave behind, and failed when run alone under --filter.
		self::$db->exec("INSERT INTO batteries (id, name) VALUES (9500, 'WireBattery')");
		self::$db->exec("INSERT INTO tasks (id, name, due_date) VALUES (9500, 'WireServedTask', DATE '2026-10-01')");
	}

	/** A task nothing else has touched. */
	private static function freshTask(string $name): int
	{
		$statement = self::$db->prepare('INSERT INTO tasks (name) VALUES (?) RETURNING id');
		$statement->execute([$name]);

		return (int)$statement->fetchColumn();
	}

	// ------------------------------------------------------------------ the request half

	/** @return array{status: int, body: string} */
	private static function send(string $method, string $path, array $headers = [], ?array $body = null, ?string $timezone = null): array
	{
		return self::sendAs(self::$key, $method, $path, $headers, $body, $timezone);
	}

	/** The same request, made by whoever holds $key. @return array{status: int, body: string} */
	private static function sendAs(string $key, string $method, string $path, array $headers = [], ?array $body = null, ?string $timezone = null): array
	{
		$spec = array_filter(
			['method' => $method, 'path' => $path, 'headers' => $headers + ['VICTUAL-API-KEY' => $key], 'body' => $body],
			fn ($v) => $v !== null
		);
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
			// '' rather than absent: the inherited environment is merged in above, so a
			// request that asked for no zone has to overwrite one an earlier one set.
			'VICTUAL_TEST_TIMEZONE' => $timezone ?? ''
		]);
		$finished = Subprocess::Completed(Subprocess::run([PHP_BINARY, __DIR__ . '/request-subprocess-helper.php', base64_encode(json_encode($spec))], $env));
		$output = $finished['stdout'];
		$errors = $finished['stderr'];

		$result = json_decode((string)$output, true);
		self::assertIsArray($result, "the request helper printed no JSON for $method $path. stdout: $output\nstderr: $errors");

		return $result;
	}

	/** GETs $path, asserts 200 and returns the decoded body. */
	private static function get(string $path)
	{
		$response = self::send('GET', $path);
		self::assertSame(200, $response['status'], "$path answered {$response['status']}: {$response['body']}");

		return json_decode($response['body'], true, flags: JSON_THROW_ON_ERROR);
	}

	// --------------------------------------------------------------------- issue #229

	/**
	 * A POST whose Content-Type is application/json with a charset parameter is accepted and its body reaches the write.
	 */
	public function testAJsonBodyWithACharsetParameterIsAccepted(): void
	{
		// The rendering Apple's swift-openapi-runtime sends and cannot be told not to.
		$response = self::send(
			'POST',
			'/api/objects/tasks',
			['Content-Type' => 'application/json; charset=utf-8'],
			['name' => 'WireTaskWithCharset']
		);

		self::assertSame(200, $response['status'], $response['body']);
		self::assertSame(
			1,
			(int)self::$db->query("SELECT count(*) FROM tasks WHERE name = 'WireTaskWithCharset'")->fetchColumn(),
			'the body of a charset-typed request reached the write'
		);
	}

	/**
	 * A POST with a bare application/json Content-Type is still accepted.
	 */
	public function testAJsonBodyWithoutParametersIsStillAccepted(): void
	{
		$response = self::send('POST', '/api/objects/tasks', ['Content-Type' => 'application/json'], ['name' => 'WireTaskPlain']);

		self::assertSame(200, $response['status'], $response['body']);
	}

	/**
	 * A Content-Type with mixed case and spacing around the semicolon is parsed as application/json and accepted.
	 */
	public function testMediaTypeParsingIsCaseInsensitiveAndTolerantOfSpacing(): void
	{
		$response = self::send('POST', '/api/objects/tasks', ['Content-Type' => 'Application/JSON ;charset=UTF-8'], ['name' => 'WireTaskCased']);

		self::assertSame(200, $response['status'], $response['body']);
	}

	/**
	 * A text/plain body is refused with 400 Bad Content-Type and nothing is written.
	 */
	public function testANonJsonContentTypeIsStillRefused(): void
	{
		$response = self::send('POST', '/api/objects/tasks', ['Content-Type' => 'text/plain'], ['name' => 'WireTaskRefused']);

		self::assertSame(400, $response['status']);
		self::assertStringContainsString('Bad Content-Type', $response['body']);
		self::assertSame(
			0,
			(int)self::$db->query("SELECT count(*) FROM tasks WHERE name = 'WireTaskRefused'")->fetchColumn()
		);
	}

	/**
	 * A Content-Type of application/jsonx, which only shares a prefix with the media type, is refused with 400.
	 */
	public function testAContentTypeThatMerelyStartsWithTheMediaTypeIsRefused(): void
	{
		// "application/jsonx" shares a prefix with the media type and is not it. The parse
		// splits on ';' and compares the whole first component, so this is a different type.
		$response = self::send('POST', '/api/objects/tasks', ['Content-Type' => 'application/jsonx'], ['name' => 'WireTaskPrefix']);

		self::assertSame(400, $response['status']);
	}

	// --------------------------------------------------------------------- issue #230

	/**
	 * Asserts the value is a JSON boolean, naming the field in the failure message.
	 */
	private static function assertBool($value, string $what): void
	{
		self::assertIsBool($value, "$what is " . var_export($value, true) . ', not a boolean');
	}

	/**
	 * The spoiled flag is a boolean on the stock booking response while undone stays an integer, and the values are converted rather than replaced by a constant.
	 */
	public function testStockLogSpoiledIsABooleanOnTheBookingResponse(): void
	{
		// The route every one of the stock booking POSTs delegates to for its response body
		// (StockApiController::StockTransactions), so this covers all of them.
		$rows = self::get('/api/stock/transactions/wire-transaction');
		self::assertCount(2, $rows);

		$spoiled = [];
		foreach ($rows as $row)
		{
			self::assertBool($row['spoiled'], 'stock_log.spoiled');
			$spoiled[] = $row['spoiled'];

			// The counter-check: undone sits in the same row and the document types it
			// integer, so it must not have been swept up. See WireBooleans::COLUMNS.
			self::assertIsInt($row['undone'], 'stock_log.undone stayed an integer');
		}

		sort($spoiled);
		self::assertSame([false, true], $spoiled, 'the value was converted, not replaced by a constant');
	}

	/**
	 * The spoiled flag is a boolean on the single-booking read.
	 */
	public function testStockLogSpoiledIsABooleanOnASingleBooking(): void
	{
		$row = self::get('/api/stock/bookings/9500');
		self::assertBool($row['spoiled'], 'stock_log.spoiled');
		self::assertTrue($row['spoiled']);
	}

	/**
	 * The spoiled flag is a boolean on every row of the generic stock_log read.
	 */
	public function testStockLogSpoiledIsABooleanOnTheGenericEntityRead(): void
	{
		$rows = self::get('/api/objects/stock_log');
		self::assertNotEmpty($rows);

		foreach ($rows as $row)
		{
			self::assertBool($row['spoiled'], 'stock_log.spoiled');
		}
	}

	/**
	 * is_aggregated_amount is a boolean on the stock list and on product details, and has_childs is still a boolean there.
	 */
	public function testIsAggregatedAmountIsABoolean(): void
	{
		foreach (self::get('/api/stock') as $row)
		{
			self::assertBool($row['is_aggregated_amount'], 'stock_current.is_aggregated_amount');
		}

		$details = self::get('/api/stock/products/9500');
		self::assertBool($details['is_aggregated_amount'], 'product_details.is_aggregated_amount');
		self::assertBool($details['has_childs'], 'product_details.has_childs, which was already a boolean');
	}

	/** Every chore flag is sent as a JSON boolean. */
	public function testChoreFlagsAreBooleans(): void
	{
		foreach (self::get('/api/objects/chores') as $row)
		{
			self::assertBool($row['track_date_only'], 'chores.track_date_only');
			self::assertBool($row['rollover'], 'chores.rollover');
		}

		$one = self::get('/api/objects/chores/9500');
		self::assertTrue($one['track_date_only'], 'the seeded 1 became true');
		self::assertFalse($one['rollover'], 'the seeded 0 became false');

		$details = self::get('/api/chores/9500');
		self::assertBool($details['chore']['track_date_only'], 'the nested chore of a ChoreDetailsResponse');
		self::assertBool($details['chore']['rollover'], 'the nested chore of a ChoreDetailsResponse');

		foreach (self::get('/api/chores') as $row)
		{
			self::assertBool($row['track_date_only'], 'chores_current.track_date_only');
			self::assertBool($row['is_rescheduled'], 'chores_current.is_rescheduled');
			self::assertBool($row['is_reassigned'], 'chores_current.is_reassigned');
		}
	}

	/** Every userfield flag is sent as a JSON boolean. */
	public function testUserfieldFlagsAreBooleans(): void
	{
		$rows = self::get('/api/objects/userfields');
		self::assertNotEmpty($rows);

		foreach ($rows as $row)
		{
			self::assertBool($row['show_as_column_in_tables'], 'userfields.show_as_column_in_tables');
			self::assertBool($row['input_required'], 'userfields.input_required');
		}
	}

	/**
	 * Every property the OpenAPI document types `boolean`, keyed by the schema that
	 * declares it, and what keeps the promise for that schema:
	 *
	 *   a shape name - the WireBooleans::COLUMNS key whose conversion serves it.
	 *   'php'        - computed as a bool in PHP; never was a 0/1 column.
	 *
	 * There is deliberately no third category for a property whose schema no path
	 * references. `StockJournal.spoiled` was one, and the answer was to delete the schema
	 * rather than to record the exemption: a documented boolean nothing can render is a
	 * promise to nobody, and a category for it is a place for the next one to hide. See
	 * testTheDeadJournalSchemasStayDeleted().
	 *
	 * Keyed by "Schema.property" rather than by property name, which is what makes
	 * ADR-0027's regression guarantee for the booleans true. A flat name list is satisfied by
	 * `spoiled` appearing anywhere in WireBooleans::COLUMNS, so documenting `spoiled` on a
	 * *second* schema - one whose route converts nothing - would pass it. A pair cannot: the
	 * new schema is an unknown key, and the assertion names it.
	 */
	private const DOCUMENTED_BOOLEANS = [
		'Chore.track_date_only' => 'chores',
		// ADR-0040 and ADR-0041: ConsumptionRecipesApiController builds these as PHP booleans; no table
		// column behind them is a SMALLINT, so there is nothing for WireBooleans to convert.
		'ConsumptionEvent.replayed' => 'php',
		// ADR-0041: ConsumptionEventService builds these as PHP booleans in the response of an external event.
		'ConsumptionExternalEvent.replayed' => 'php',
		'ConsumptionExternalEvent.stale' => 'php',
		'ConsumptionRecipeSummary.consume' => 'php',
		'ConsumptionRecipeSummary.edit' => 'php',
		'ConsumptionRecipeSummary.is_owner' => 'php',
		'ConsumptionRecipeSummary.read' => 'php',
		'ConsumptionRecipeSummary.share' => 'php',
		'ConsumptionRecipeSummary.undo' => 'php',
		// ADR-0042: ConsumptionRefillService builds the history of a prescription's fills in PHP.
		'RefillFill.is_current' => 'php',
		'ConsumptionShare.consume' => 'php',
		'ConsumptionShare.edit' => 'php',
		'ConsumptionShare.read' => 'php',
		'ConsumptionShare.share' => 'php',
		'ConsumptionShare.undo' => 'php',
		'ConsumptionShareRights.consume' => 'php',
		'ConsumptionShareRights.edit' => 'php',
		'ConsumptionShareRights.share' => 'php',
		'ConsumptionShareRights.undo' => 'php',
		// LabelWorkerCredentialService::Rotate() returns the literal PHP array ['revoked' => true, ...] (line 125) for a
		// reused credential; no column is behind it, so there is nothing for WireBooleans to convert.
		'CredentialRevoked.revoked' => 'php',
		'Chore.rollover' => 'chores',
		'CurrentChoreResponse.track_date_only' => 'chores_current',
		'CurrentChoreResponse.is_rescheduled' => 'chores_current',
		'CurrentChoreResponse.is_reassigned' => 'chores_current',
		'CurrentStockResponse.is_aggregated_amount' => 'stock_current',
		'CurrentStockResponse.value_incomplete' => 'stock_current',
		'CurrentUserCapabilities.read_only' => 'php',
		'CurrentUserCapabilities.scoped' => 'php',
		// ADR-0067: LoginRequirement::State() computes two of them in PHP. The third is a BOOLEAN column,
		// not a 0/1 one, and the driver returns it as a bool.
		'LoginRequirement.available' => 'php',
		'LoginRequirement.keeps_password' => 'php',
		'LoginRequirement.required' => 'php',
		'ProductDetailsResponse.has_childs' => 'php',
		'ProductDetailsResponse.is_aggregated_amount' => 'product_details',
		'ProductDetailsResponse.stock_value_incomplete' => 'product_details',
		'RecipeFulfillmentResponse.need_fulfilled' => 'recipes_resolved',
		'RecipeFulfillmentResponse.need_fulfilled_with_shopping_list' => 'recipes_resolved',
		'RecipeFulfillmentResponse.prices_incomplete' => 'recipes_resolved',
		'StockLogEntry.spoiled' => 'stock_log',
		'PermissionExplanation.read_only' => 'php',
		'ExplainedPermission.effective' => 'php',
		// ServiceAccountsService returns PostgreSQL boolean expressions.
		'ServiceAccount.revoked' => 'php',
		'ServiceCredential.revoked' => 'php',
		'ServicePackage.retired' => 'php',
		// GroupsService derives this boolean without returning the provider mapping.
		'UserGroup.managed' => 'php',
		'UserGroupDetail.managed' => 'php',
		'Userfield.input_required' => 'userfields',
		'Userfield.show_as_column_in_tables' => 'userfields'
	];

	/**
	 * The other direction: every (shape, property) WireBooleans converts, and the route
	 * this class reads the converted value back from.
	 *
	 * `null` means no route reaches the shape at all, and the one that carries it is checked
	 * rather than asserted by hand - see testTheUnprovenShapeIsStillUnreachable(). It stays
	 * in WireBooleans::COLUMNS because `Userfield.show_as_column_in_tables` is still a
	 * documented boolean and the conversion is right if a route ever answers the view's rows
	 * whole; what is recorded here is that today nothing proves it.
	 *
	 * `uihelper_stock_journal.spoiled` used to be the other one. It was not kept: the
	 * `StockJournal` schema that documented the property was deleted, so the conversion had
	 * no promise left to serve. The difference between the two is whether some schema still
	 * types the property `boolean` - see testTheDeadJournalSchemasStayDeleted().
	 *
	 * The point of the pairing is that a converted property with no response behind it is
	 * indistinguishable, in a name list, from one converted on every read. "Something converts
	 * it" is only worth asserting if something also reads the converted value back, which is
	 * what the routes named here are for.
	 */
	private const CONVERSION_COVERAGE = [
		'stock_log.spoiled' => '/api/objects/stock_log',
		'stock_current.is_aggregated_amount' => '/api/stock',
		'stock_current.value_incomplete' => '/api/stock',
		'product_details.is_aggregated_amount' => '/api/stock/products/9500',
		'product_details.stock_value_incomplete' => '/api/stock/products/9500',
		'chores.track_date_only' => '/api/objects/chores',
		'chores.rollover' => '/api/objects/chores',
		'chores_current.track_date_only' => '/api/chores',
		'chores_current.is_rescheduled' => '/api/chores',
		'chores_current.is_reassigned' => '/api/chores',
		'recipes_resolved.need_fulfilled' => '/api/recipes/fulfillment',
		'recipes_resolved.need_fulfilled_with_shopping_list' => '/api/recipes/fulfillment',
		'recipes_resolved.prices_incomplete' => '/api/recipes/fulfillment',
		'recipes_pos_resolved.need_fulfilled' => '/api/objects/recipes_pos_resolved',
		'recipes_pos_resolved.need_fulfilled_with_shopping_list' => '/api/objects/recipes_pos_resolved',
		'userfields.show_as_column_in_tables' => '/api/objects/userfields',
		'userfields.input_required' => '/api/objects/userfields',
		'userfield_values_resolved.show_as_column_in_tables' => null
	];

	/**
	 * Every property the document types `boolean` is declared here, against the schema that
	 * documents it, and whatever is named as keeping the promise really does.
	 */
	public function testEveryDocumentedBooleanIsAccountedFor(): void
	{
		$documented = [];
		foreach (self::spec()['components']['schemas'] as $schema => $body)
		{
			if (is_array($body))
			{
				self::collectBooleanProperties($body, (string)$schema, $documented);
			}
		}
		sort($documented);

		$declared = array_keys(self::DOCUMENTED_BOOLEANS);
		sort($declared);

		self::assertSame(
			$declared,
			$documented,
			'the document and DOCUMENTED_BOOLEANS disagree. Added to the document with nothing '
				. 'converting it: ' . (implode(', ', array_diff($documented, $declared)) ?: 'none')
				. '. Declared here but no longer in the document: '
				. (implode(', ', array_diff($declared, $documented)) ?: 'none')
		);

		foreach (self::DOCUMENTED_BOOLEANS as $pair => $shape)
		{
			if ($shape === 'php')
			{
				continue;
			}

			[, $property] = explode('.', $pair, 2);
			self::assertContains(
				$property,
				WireBooleans::ColumnsOf($shape),
				"$pair names shape '$shape', which does not convert '$property'"
			);
		}
	}

	/**
	 * And the converse: nothing is converted that this class does not read back off a
	 * response, except the two shapes no route reaches.
	 */
	public function testEveryConvertedPropertyIsProvenByAResponse(): void
	{
		$converted = [];
		foreach (WireBooleans::COLUMNS as $shape => $columns)
		{
			foreach ($columns as $column)
			{
				$converted[] = "$shape.$column";
			}
		}
		sort($converted);

		$covered = array_keys(self::CONVERSION_COVERAGE);
		sort($covered);

		self::assertSame(
			$covered,
			$converted,
			'converted with no entry here: ' . (implode(', ', array_diff($converted, $covered)) ?: 'none')
				. '. Listed here but no longer converted: '
				. (implode(', ', array_diff($covered, $converted)) ?: 'none')
		);
	}

	/**
	 * The response assertion the two tables above are only bookkeeping without: each route
	 * is fetched and the property it is named for is a boolean on a row that has it.
	 *
	 * "on a row that has it" is asserted rather than assumed - a route that answered no
	 * rows, or rows without the key, would otherwise pass this vacuously, which is the same
	 * class of hole the name list had.
	 */
	public function testTheConvertedPropertiesAreBooleansOnTheirRoutes(): void
	{
		$byRoute = [];
		foreach (self::CONVERSION_COVERAGE as $pair => $route)
		{
			if ($route !== null)
			{
				[, $property] = explode('.', $pair, 2);
				$byRoute[$route][] = $property;
			}
		}

		foreach ($byRoute as $route => $properties)
		{
			$body = self::get($route);
			$rows = array_is_list($body) ? $body : [$body];
			self::assertNotEmpty($rows, "$route answered no rows, so it proves nothing");

			foreach ($properties as $property)
			{
				$seen = 0;
				foreach ($rows as $row)
				{
					if (array_key_exists($property, $row))
					{
						$seen++;
						self::assertBool($row[$property], "$route: $property");
					}
				}

				self::assertGreaterThan(0, $seen, "no row of $route carries '$property'");
			}
		}
	}

	/**
	 * `StockJournal` and `StockJournalSummary` described `uihelper_stock_journal` and
	 * `uihelper_stock_journal_summary`, which `StockController::Journal()` and
	 * `::JournalSummary()` read for the two Blade pages only. No path referenced either
	 * schema and neither view is an `ExposedEntity`, so `StockJournal.spoiled` was a
	 * documented boolean no response could ever carry. They were removed rather than routed:
	 * exposing the journal is surface growth that plan 14 lists among the gaps it says are
	 * "argued explicitly rather than slipped in", which a documented-boolean cleanup is not
	 * the place to do.
	 *
	 * This pins the removal from both ends. Re-declaring either schema fails here, and so
	 * does the thing that would make re-declaring it legitimate - a route that answers these
	 * rows - because that route would have to name a schema and this test would be the one
	 * to revisit. The Blade pages are untouched and stay the only reader.
	 */
	public function testTheDeadJournalSchemasStayDeleted(): void
	{
		$spec = self::spec();

		foreach (['StockJournal', 'StockJournalSummary'] as $schema)
		{
			self::assertArrayNotHasKey(
				$schema,
				$spec['components']['schemas'],
				"$schema is declared again. If a route now answers these rows, the schema belongs "
					. 'to that route and DOCUMENTED_BOOLEANS/CONVERSION_COVERAGE have to grow with it.'
			);
		}

		foreach (['uihelper_stock_journal', 'uihelper_stock_journal_summary'] as $entity)
		{
			self::assertNotContains($entity, $spec['components']['schemas']['ExposedEntity']['enum']);
			self::assertSame(400, self::send('GET', "/api/objects/$entity")['status'], $entity);
		}

		// And nothing converts the view's spoiled any more, because no schema documents it.
		self::assertSame([], WireBooleans::ColumnsOf('uihelper_stock_journal'));
	}

	/**
	 * The shape CONVERSION_COVERAGE records as unproven is unproven because nothing can
	 * reach it, not because nobody wrote the test. Both halves are checked, so this fails
	 * the day a route makes it reachable and the coverage table has to grow.
	 */
	public function testTheUnprovenShapeIsStillUnreachable(): void
	{
		$spec = self::spec();
		$exposed = $spec['components']['schemas']['ExposedEntity']['enum'];

		// userfield_values_resolved: not exposed, and the one route that reads the view
		// (GET /userfields/{entity}/{objectId}) reduces its rows to name => value pairs, so
		// show_as_column_in_tables never reaches a response from it.
		self::assertNotContains('userfield_values_resolved', $exposed);
		self::assertSame(400, self::send('GET', '/api/objects/userfield_values_resolved')['status']);

		$values = self::get('/api/userfields/products/9500');
		self::assertArrayNotHasKey('show_as_column_in_tables', $values);
		self::assertArrayHasKey('wire_field', $values, 'the seeded userfield is what came back, as name => value');
	}

	/** Preserve JSON arrays and objects while checking the three representations of userfield values. */
	public function testUserfieldValuesWithNoDefinitionsNamedFieldsAndNumericNames(): void
	{
		$schema = self::spec()['paths']['/userfields/{entity}/{objectId}']['get']['responses'][200]['content']['application/json']['schema'];
		self::assertSame('#/components/schemas/UserfieldValues', $schema['$ref']);
		$read = static function (string $entity) {
			$response = self::send('GET', "/api/userfields/$entity/9500");
			self::assertSame(200, $response['status']);
			$body = json_decode($response['body'], false, flags: JSON_THROW_ON_ERROR);
			self::assertSame([], self::validateAgainstMember($body, 'UserfieldValues'));
			return $body;
		};

		self::assertSame([], $read('locations'));
		self::assertObjectHasProperty('wire_field', $read('products'));

		// PHP encodes consecutive numeric keys starting at zero as a JSON list.
		self::$db->exec("INSERT INTO userfields (id, entity, name, caption, type) VALUES (9550, 'locations', '0', 'First', 'text')");
		try
		{
			self::assertSame([null], $read('locations'));
			self::$db->exec("INSERT INTO userfield_values (field_id, object_id, value) VALUES (9550, '9500', 'shelf')");
			self::assertSame(['shelf'], $read('locations'));
			self::assertNotEmpty(self::validateAgainstMember([true], 'UserfieldValues'));
		}
		finally
		{
			self::$db->exec('DELETE FROM userfield_values WHERE field_id = 9550; DELETE FROM userfields WHERE id = 9550');
		}
	}

	/** The server treats omitted and null IDs alike, but still needs one target and a valid location policy. */
	public function testConsumptionMappingInputRejectsContradictoryIds(): void
	{
		$product = [
			'product_id' => 9500, 'location' => ['mode' => 'single'], 'effective_from' => '2026-01-01T00:00:00Z'
		];
		foreach ([
			[400, ['product_id' => null, 'recipe_id' => null]],
			[400, ['recipe_id' => 1]],
			[400, ['product_id' => null, 'recipe_id' => 1, 'qu_id' => 9500]],
			[400, ['product_id' => 0]],
			[400, ['quantity_factor' => 0]],
			[400, ['unit_labels' => ['tablet', 'tablet']]],
			[422, ['location' => ['mode' => 'fixed', 'location_id' => null]]],
			[422, ['location' => ['mode' => 'explicit', 'location_id' => 9500]]]
		] as [$status, $override])
		{
			$input = $override + $product;
			self::assertNotEmpty(self::validateAgainstMember($input, 'ConsumptionMappingInput'), json_encode($input));
			$response = self::send('PUT', '/api/consumption/mappings/wire/invalid', [], $input);
			self::assertSame($status, $response['status'], $response['body']);
		}
	}

	/** Both targets and all three location modes return the same keys, with nulls for unused IDs. */
	public function testConsumptionMappingResponsesIncludeNullableIds(): void
	{
		$paths = self::spec()['paths'];
		$collection = '/consumption/mappings';
		$resource = $collection . '/{source_system}/{medication_ref}';
		$path = '/api' . $collection . '/wire/medicine';
		$recipe = self::send('POST', '/api/consumption/recipes', [], [
			'name' => 'Wire dose', 'lines' => [['product_id' => 9500, 'amount' => 1, 'qu_id' => 9500]]
		]);
		self::assertSame(200, $recipe['status'], $recipe['body']);
		$id = json_decode($recipe['body'], true, flags: JSON_THROW_ON_ERROR)['created_object_id'];

		foreach ([
			[201, ['product_id' => 9500, 'recipe_id' => null, 'quantity_factor' => null, 'unit_labels' => null],
				['mode' => 'single', 'location_id' => null]],
			[200, ['product_id' => 9500], ['mode' => 'fixed', 'location_id' => 9500]],
			[200, ['recipe_id' => (int)$id, 'product_id' => null, 'qu_id' => null], ['mode' => 'explicit']]
		] as [$status, $target, $location])
		{
			$input = $target + ['location' => $location, 'effective_from' => '2026-01-01T00:00:00Z'];
			self::assertSame([], self::validateAgainstMember($input, 'ConsumptionMappingInput'));
			$put = self::send('PUT', $path, [], $input);
			self::assertSame($status, $put['status'], $put['body']);
			$row = json_decode($put['body'], true, flags: JSON_THROW_ON_ERROR);
			self::assertSame($target['product_id'] ?? null, $row['product_id']);
			self::assertSame($target['recipe_id'] ?? null, $row['recipe_id']);
			self::assertSame($location + ['location_id' => null], $row['location']);
			self::assertSame([], self::validateAgainstMember($row, 'ConsumptionMapping'));
			self::assertSame($row, self::get($path));
			self::assertSame([$row], self::get('/api' . $collection));
		}

		self::assertSame('#/components/schemas/ConsumptionMappingInput',
			$paths[$resource]['put']['requestBody']['content']['application/json']['schema']['$ref']);
		foreach ([
			$paths[$collection]['get']['responses'][200]['content']['application/json']['schema']['items'],
			$paths[$resource]['get']['responses'][200]['content']['application/json']['schema'],
			$paths[$resource]['put']['responses'][200]['content']['application/json']['schema'],
			$paths[$resource]['put']['responses'][201]['content']['application/json']['schema']
		] as $schema)
		{
			self::assertSame('#/components/schemas/ConsumptionMapping', $schema['$ref']);
		}

		// Deleting a recipe preserves its mapping with neither target (migration 0306).
		self::assertSame(204, self::send('DELETE', "/api/consumption/recipes/$id")['status']);
		$row = self::get($path);
		self::assertNull($row['recipe_id']);
		self::assertNull($row['product_id']);
		self::assertSame([], self::validateAgainstMember($row, 'ConsumptionMapping'));
		self::assertNotEmpty(self::validateAgainstMember($row, 'ConsumptionMappingInput'));
		unset($row['recipe_id']);
		self::assertNotEmpty(self::validateAgainstMember($row, 'ConsumptionMapping'));
	}

	/**
	 * Collects "$schema.property" for every property anywhere below $node - the body of one
	 * schema - that is typed `boolean`.
	 *
	 * Keyed off a "properties" map rather than off any object carrying a type, so that a
	 * boolean *parameter* or a boolean inside a request body is not mistaken for a response
	 * property this class is responsible for. The schema name is carried down unchanged: a
	 * boolean nested inside a property of a schema is still that schema's promise, and
	 * there are none today.
	 *
	 * @param array<string,mixed> $node
	 * @param string[] $into
	 */
	private static function collectBooleanProperties(array $node, string $schema, array &$into): void
	{
		foreach ($node['properties'] ?? [] as $name => $property)
		{
			if (!is_array($property))
			{
				continue;
			}

			$type = $property['type'] ?? null;

			if ($type === 'boolean' || (is_array($type) && in_array('boolean', $type, true)))
			{
				$into[] = "$schema.$name";
			}
		}

		foreach ($node as $child)
		{
			if (is_array($child))
			{
				self::collectBooleanProperties($child, $schema, $into);
			}
		}
	}

	// --------------------------------------------------------------------- issue #231

	/**
	 * ADR-0027 decision 2: every instant property is `format: date-time` with the wire
	 * pattern, and the local wall-clock pattern is gone from the document. The two
	 * documented exceptions are `TimeResponse.time_local`, which carries the server's
	 * offset (open question 1), and `time_local_sqlite3`, which may be empty.
	 */
	public function testEveryInstantIsTypedDateTimeWithTheWirePattern(): void
	{
		$spec = self::spec();
		$wire = [];
		$other = [];
		$walk = function (array $node, string $path) use (&$walk, &$wire, &$other)
		{
			if (($node['format'] ?? null) === 'date-time')
			{
				if (($node['pattern'] ?? null) === Instant::WIRE_PATTERN)
				{
					$wire[] = $path;
				}
				else
				{
					$other[] = $path;
				}
			}

			foreach ($node as $key => $child)
			{
				if (is_array($child))
				{
					$walk($child, $path . '/' . $key);
				}
			}
		};
		$walk($spec, '');

		self::assertSame([
			'/paths//labels/attempts/{attemptId}/evidence/post/requestBody/content/application/json/schema/properties/observed_at',
			// ADR-0041: the `since` filter of the external event list is a request parameter, sent with the client's offset.
			'/paths//consumption/events/get/parameters/1/schema',
			'/components/schemas/ConsumptionConsumeRequest/properties/occurred_at',
			'/components/schemas/TimeResponse/properties/time_local',
			// ADR-0041: request fields of the external event contract. A client writes the time with its own offset
			// (the booked date is the date written in that offset); every instant the API sends back carries the wire pattern.
			'/components/schemas/ConsumptionEventSubmission/properties/occurred_at',
			'/components/schemas/ConsumptionEventSubmission/properties/source_updated_at',
			'/components/schemas/ConsumptionMappingInput/properties/effective_from'
		], $other, 'only request fields and time_local are date-time without the wire pattern');
		self::assertGreaterThanOrEqual(40, count($wire), 'every instant on the legacy and label surfaces');

		$localPattern = [];
		self::collectPattern($spec, '^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$', '', $localPattern);
		self::assertSame([], $localPattern, 'nothing documents the old local wall-clock rendering');
	}

	/**
	 * Timestamps from a base table column, the changed-time row and the PHP clock match the wire pattern, and the document declares that pattern with the date-time format for those three properties.
	 */
	public function testTheWireRenderingIsSentWhereverItIsDocumented(): void
	{
		$rendering = '/' . Instant::WIRE_PATTERN . '/D';

		// Responses whose timestamps come from three different places: a base table
		// column, the changed-time row and PHP's own clock.
		$unit = self::get('/api/objects/quantity_units/9500');
		self::assertMatchesRegularExpression($rendering, $unit['row_created_timestamp']);

		$changed = self::get('/api/system/db-changed-time');
		self::assertMatchesRegularExpression($rendering, $changed['changed_time']);

		$time = self::get('/api/system/time');
		self::assertMatchesRegularExpression($rendering, $time['time_utc']);

		$schemas = self::spec()['components']['schemas'];
		foreach ([['QuantityUnit', 'row_created_timestamp'], ['DbChangedTimeResponse', 'changed_time'], ['TimeResponse', 'time_utc']] as [$schema, $property])
		{
			$documented = $schemas[$schema]['properties'][$property];
			self::assertSame('date-time', $documented['format'] ?? null, "$schema.$property");
			self::assertSame(Instant::WIRE_PATTERN, $documented['pattern'], "$schema.$property");
		}
	}

	/**
	 * A text column holding text that looks exactly like PostgreSQL's TIMESTAMPTZ rendering
	 * is not rewritten: InstantStatement decides by the column's type, never by the value.
	 */
	public function testTimestampShapedTextIsLeftAlone(): void
	{
		$text = '2026-10-04 14:30:00-04';
		self::$db->prepare('UPDATE quantity_units SET description = ? WHERE id = 9500')->execute([$text]);

		try
		{
			$unit = self::get('/api/objects/quantity_units/9500');
			self::assertSame($text, $unit['description']);
			self::assertMatchesRegularExpression('/' . Instant::WIRE_PATTERN . '/D', $unit['row_created_timestamp']);
		}
		finally
		{
			self::$db->prepare('UPDATE quantity_units SET description = NULL WHERE id = 9500')->execute();
		}
	}

	/**
	 * The document types the date-backed properties of Task, CurrentTaskResponse and ProductPriceHistory with the date format.
	 */
	public function testDateBackedColumnsAreTypedDate(): void
	{
		$schemas = self::spec()['components']['schemas'];

		foreach ([['Task', 'due_date'], ['CurrentTaskResponse', 'due_date'], ['ProductPriceHistory', 'date']] as [$schema, $property])
		{
			self::assertSame('date', $schemas[$schema]['properties'][$property]['format'] ?? null, "$schema.$property");
		}
	}

	/**
	 * `time_utc` is UTC, which is the first of the two exceptions ADR-0027 decision 2
	 * enumerates - and the one the document used to get wrong, by carrying `time_local`'s
	 * description verbatim ("the server's configured time zone") onto a value rendered
	 * through `new \DateTimeZone('UTC')`.
	 *
	 * Asserted against the response's own `timestamp`, so it holds whatever zone the server
	 * is configured for - including a host already running in UTC, where the two renderings
	 * coincide and a comparison between them would prove nothing.
	 */
	public function testTimeUtcIsUtcAndTheDocumentSaysSo(): void
	{
		$time = self::get('/api/system/time');

		self::assertSame(
			gmdate('Y-m-d\\TH:i:s', $time['timestamp']) . '.000000Z',
			$time['time_utc'],
			'time_utc is not the wire rendering of its own timestamp'
		);
		self::assertSame(
			(new \DateTimeImmutable('@' . $time['timestamp']))
				->setTimezone(new \DateTimeZone($time['timezone']))
				->format('Y-m-d\\TH:i:s.uP'),
			$time['time_local'],
			'time_local is not the configured zone rendering of its own timestamp, with that zone\'s offset'
		);
		self::assertEquals(new \DateTimeImmutable($time['time_utc']), new \DateTimeImmutable($time['time_local']), 'the two name the same instant');

		$documented = self::spec()['components']['schemas']['TimeResponse']['properties'];
		self::assertStringContainsString('UTC', $documented['time_utc']['description']);
		self::assertSame('^\\d{4}-\\d{2}-\\d{2}T\\d{2}:\\d{2}:\\d{2}\\.\\d{6}[+-]\\d{2}:\\d{2}$', $documented['time_local']['pattern']);
		self::assertMatchesRegularExpression('/' . $documented['time_local']['pattern'] . '/D', $time['time_local']);
	}

	/**
	 * The label surface is under the same rule: `labels.retired_at` was rendered as
	 * PostgreSQL renders a TIMESTAMPTZ (`2026-03-04 05:06:07.891011-05`) and is now the wire
	 * rendering, its microseconds kept (ADR-0027 open question 2).
	 */
	public function testTheLabelSurfaceSendsTheWireRendering(): void
	{
		$body = self::get('/api/labels/resolve/' . self::RETIRED_LABEL_UID);

		self::assertSame('retired', $body['status']);
		self::assertSame('WireRetiredShelf', $body['snapshot']['name']);
		self::assertMatchesRegularExpression('/' . Instant::WIRE_PATTERN . '/D', $body['retired_at'], 'retired_at: ' . $body['retired_at']);

		// The fixture stores TIMESTAMPTZ '2026-03-04 05:06:07.891011-05'.
		self::assertSame('2026-03-04T10:06:07.891011Z', $body['retired_at'], 'the stored instant, microseconds included');

		$documented = self::spec()['paths']['/labels/resolve/{code}']['get']['responses']['200']
			['content']['application/json']['schema']['oneOf'][2]['properties']['retired_at'];
		self::assertSame('date-time', $documented['format']);
		self::assertSame(Instant::WIRE_PATTERN, $documented['pattern']);
	}

	/** @param array<string,mixed> $node */
	private static function collectPattern(array $node, string $pattern, string $path, array &$into): void
	{
		if (($node['pattern'] ?? null) === $pattern)
		{
			$into[] = $path;
		}

		foreach ($node as $key => $child)
		{
			if (is_array($child))
			{
				self::collectPattern($child, $pattern, $path . '/' . $key, $into);
			}
		}
	}

	/** @param array<string,mixed> $node */
	private static function collectFormat(array $node, string $format, string $path, array &$into): void
	{
		if (($node['format'] ?? null) === $format)
		{
			$into[] = $path;
		}

		foreach ($node as $key => $child)
		{
			if (is_array($child))
			{
				self::collectFormat($child, $format, $path . '/' . $key, $into);
			}
		}
	}

	// ------------------------------------------------- ADR-0028, the three write times

	/**
	 * The renderings the three fields accept, and the instant each must be stored and sent
	 * back as (ADR-0028, as amended by ADR-0027 decision 2).
	 *
	 * An offset-bearing value names its instant directly, so its expectation is written as
	 * the wire string. An offset-free one is a wall clock in the server's zone, and its
	 * expectation is computed by PostgreSQL - an oracle independent of the PHP under test -
	 * for whichever zone the suite runs in. Fractions are kept to the microsecond and later
	 * digits are dropped, not rounded.
	 *
	 * @return array<string, array{0: string, 1: string|null}> value => [literal, instant]
	 */
	private static function acceptedRenderings(): array
	{
		return [
			'the former storage rendering' => ['2026-03-04 05:06:07', null],
			'a bare date' => ['2026-03-04', null],
			// "RFC 3339 shaped", not RFC 3339: that grammar requires the offset the first of
			// these omits, and permits a leap second wrongShape() refuses. ADR-0028 decision 2.
			'the T form without an offset, which RFC 3339 does not allow' => ['2026-03-04T05:06:07', null],
			'the T form in UTC' => ['2026-03-04T05:06:07Z', '2026-03-04T05:06:07.000000Z'],
			'the T form with an offset' => ['2026-03-04T05:06:07+02:00', '2026-03-04T03:06:07.000000Z'],
			'the T form with fractional seconds' => ['2026-03-04T05:06:07.123Z', '2026-03-04T05:06:07.123000Z'],
			// Seven digits is .NET's round-trip format and nine is Go's RFC3339Nano. Both are
			// accepted and kept to the microsecond; the seventh digit (7) is dropped, not
			// rounded up.
			'more fractional digits than TIMESTAMPTZ holds' => ['2026-03-04T05:06:07.1234567Z', '2026-03-04T05:06:07.123456Z'],
			'fractional nanoseconds' => ['2026-03-04T05:06:07.123456789+02:00', '2026-03-04T03:06:07.123456Z'],
			'a wall clock with a fraction' => ['2026-03-04T05:06:07.5', null]
		];
	}

	/** What each accepted rendering must be stored and sent back as. */
	private static function expectedFor(string $literal, ?string $instant): string
	{
		if ($instant !== null)
		{
			return $instant;
		}

		// No offset: a wall clock in the zone the application's own connection is set to. A
		// bare date is its midnight.
		$wallClock = strlen($literal) === 10 ? $literal . ' 00:00:00' : str_replace('T', ' ', $literal);
		$statement = self::$db->prepare("SELECT to_char((?::timestamp AT TIME ZONE current_setting('TimeZone')) AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US\"Z\"')");
		$statement->execute([$wallClock]);

		return (string)$statement->fetchColumn();
	}

	/**
	 * Values in none of the accepted renderings, so the schema's `pattern` refuses them too.
	 */
	private static function wrongShape(): array
	{
		return [
			'an empty string' => '',
			'prose' => 'yesterday afternoon',
			'a relative expression new DateTimeImmutable() would have taken' => 'tomorrow',
			'the word now, likewise' => 'now',
			'a Unix timestamp' => '1772600767',
			'a truncated time' => '2026-03-04 05:06',
			'basic-format ISO 8601' => '20260304T050607Z',
			'a space separator with an offset, which this API never renders' => '2026-03-04 05:06:07+02:00',
			'an hour no day has' => '2026-03-04 25:06:07',
			'a minute no hour has' => '2026-03-04T05:60:07Z',
			'a second no minute has, leap seconds included' => '2026-03-04T05:06:60Z',
			'an offset with sixty minutes in it' => '2026-03-04T05:06:07+02:60',
			'an offset no zone has' => '2026-03-04T05:06:07+24:00',
			// The one that was booking a date four days off the one it named: as plain
			// \d{2} the pattern took it and createFromFormat() read it as a hundred-hour
			// offset without a warning. CodeRabbit, pull request 235.
			'an offset that is not a time at all' => '2026-03-04T05:06:07+99:99',
			// Valid RFC 3339 and refused on purpose: createFromFormat() reads it as
			// 2017-01-01 00:00:00, so taking it would book a different day without a word,
			// and a TIMESTAMP column cannot hold a leap second anyway. ADR-0028 decision 2.
			'a leap second, which RFC 3339 allows and nothing here can hold' => '2016-12-31T23:59:60Z',
			'a month there is no thirteenth of' => '2026-13-04 00:00:00',
			'a thirty-second of the month' => '2026-03-32 00:00:00'
		];
	}

	/**
	 * Values the server refuses that the schema's `pattern` cannot, and is not expected to.
	 *
	 * Every component of the pattern is range-bounded, so an impossible hour, minute, second
	 * or offset is refused by the document as well. What a regular expression cannot say is
	 * **how many days a month has** - and that is all that is left here.
	 *
	 * That is the one place the document is deliberately looser than the server, and
	 * testNothingTheDocumentedPatternRefusesIsAccepted() proves it is the *only* one rather
	 * than leaving it asserted here and hoped for elsewhere.
	 */
	private static function rightShapeNotATime(): array
	{
		return [
			'a day February does not have' => '2026-02-30 00:00:00',
			'a thirty-first of April' => '2026-04-31T00:00:00Z'
		];
	}

	/** Values none of the three routes may read as a time, by any route. */
	private static function unreadableValues(): array
	{
		return self::wrongShape() + self::rightShapeNotATime() + [
			'null' => null,
			'a number' => 1772600767,
			'an object' => ['at' => '2026-03-04 05:06:07']
		];
	}

	/**
	 * Executing a chore, charging a battery and completing a task without a timestamp book the current time, not an earlier one.
	 */
	public function testAnAbsentTimestampBooksTheCurrentTime(): void
	{
		// Wire renderings compare as text in chronological order (ADR-0027 decision 2).
		$before = Instant::Now();

		$chore = self::send('POST', '/api/chores/9501/execute', [], []);
		self::assertSame(200, $chore['status'], $chore['body']);
		$choreRow = json_decode($chore['body'], true, flags: JSON_THROW_ON_ERROR);
		self::assertGreaterThanOrEqual($before, $choreRow['tracked_time'], 'chores_log.tracked_time');

		$battery = self::send('POST', '/api/batteries/9500/charge', [], []);
		self::assertSame(200, $battery['status'], $battery['body']);
		$batteryRow = json_decode($battery['body'], true, flags: JSON_THROW_ON_ERROR);
		self::assertGreaterThanOrEqual($before, $batteryRow['tracked_time'], 'battery_charge_cycles.tracked_time');

		$taskId = self::freshTask('WireTaskDefaultNow');
		$task = self::send('POST', '/api/tasks/' . $taskId . '/complete', [], []);
		self::assertSame(204, $task['status'], $task['body']);
		self::assertGreaterThanOrEqual($before, self::taskDoneTimestamp($taskId), 'tasks.done_timestamp');
	}

	/**
	 * Each accepted timestamp literal sent to chore execution, battery charge and task completion is stored and returned in the documented wire rendering.
	 */
	public function testAnAcceptedRenderingIsStoredAsTheDocumentedOne(): void
	{
		foreach (self::acceptedRenderings() as $what => [$literal, $instant])
		{
			$expected = self::expectedFor($literal, $instant);

			$chore = self::send('POST', '/api/chores/9501/execute', [], ['tracked_time' => $literal]);
			self::assertSame(200, $chore['status'], "chore execution, $what: {$chore['body']}");
			self::assertSame(
				$expected,
				json_decode($chore['body'], true, flags: JSON_THROW_ON_ERROR)['tracked_time'],
				"chore execution, $what ($literal)"
			);

			$battery = self::send('POST', '/api/batteries/9500/charge', [], ['tracked_time' => $literal]);
			self::assertSame(200, $battery['status'], "battery charge, $what: {$battery['body']}");
			self::assertSame(
				$expected,
				json_decode($battery['body'], true, flags: JSON_THROW_ON_ERROR)['tracked_time'],
				"battery charge, $what ($literal)"
			);

			$taskId = self::freshTask('WireTaskAccepts ' . $literal);
			$task = self::send('POST', '/api/tasks/' . $taskId . '/complete', [], ['done_time' => $literal]);
			self::assertSame(204, $task['status'], "task completion, $what: {$task['body']}");
			self::assertSame($expected, self::taskDoneTimestamp($taskId), "task completion, $what ($literal)");
		}
	}

	/**
	 * The regression this whole section exists for. Every one of these used to be answered
	 * 200 with the current time booked in place of the caller's value, so an assertion on
	 * the status alone would have passed against the defect; what makes it a test of the
	 * defect is that nothing was written at all.
	 */
	public function testAValueTheServerCannotUseIsRefusedAndNothingIsBooked(): void
	{
		foreach (self::unreadableValues() as $what => $value)
		{
			$chores = self::rowCount('chores_log');
			$response = self::send('POST', '/api/chores/9501/execute', [], ['tracked_time' => $value]);
			self::assertSame(400, $response['status'], "chore execution, $what: {$response['body']}");
			self::assertStringContainsString('tracked_time', $response['body'], "chore execution, $what");
			self::assertSame($chores, self::rowCount('chores_log'), "chore execution, $what: nothing was booked");

			$cycles = self::rowCount('battery_charge_cycles');
			$response = self::send('POST', '/api/batteries/9500/charge', [], ['tracked_time' => $value]);
			self::assertSame(400, $response['status'], "battery charge, $what: {$response['body']}");
			self::assertStringContainsString('tracked_time', $response['body'], "battery charge, $what");
			self::assertSame($cycles, self::rowCount('battery_charge_cycles'), "battery charge, $what: nothing was booked");

			$taskId = self::freshTask('WireTaskRefuses: ' . $what);
			$response = self::send('POST', '/api/tasks/' . $taskId . '/complete', [], ['done_time' => $value]);
			self::assertSame(400, $response['status'], "task completion, $what: {$response['body']}");
			self::assertStringContainsString('done_time', $response['body'], "task completion, $what");
			self::assertNull(self::taskDoneTimestamp($taskId), "task completion, $what: the task was not completed");
		}
	}

	/**
	 * A wall clock the server's zone skipped is refused, on all three routes.
	 *
	 * `2026-03-08 02:30:00` does not happen in `America/New_York`: the clock goes from
	 * 01:59:59 to 03:00:00. PHP moves such a value forward to 03:30 and reports no warning
	 * for it, so before this the routes answered 200 and booked an hour later than the one
	 * the caller wrote - the defect ADR-0028 exists to remove, arriving by a different door.
	 * Found in review of pull request 235.
	 *
	 * The suite runs on UTC, which has no skipped hour, so this is the one case that has to
	 * say which zone the server is in (VICTUAL_TEST_TIMEZONE, read by
	 * tests/Pgsql/request-subprocess-helper.php).
	 */
	public function testAWallClockTheServersZoneSkippedIsRefused(): void
	{
		foreach (['2026-03-08 02:30:00', '2026-03-08T02:30:00'] as $skipped)
		{
			$chores = self::rowCount('chores_log');
			$response = self::send('POST', '/api/chores/9501/execute', [], ['tracked_time' => $skipped], self::DST_ZONE);
			self::assertSame(400, $response['status'], "chore execution, $skipped: {$response['body']}");
			self::assertStringContainsString('tracked_time', $response['body']);
			self::assertStringContainsString('daylight saving', $response['body'], 'the refusal says why, rather than reciting the shape the value already has');
			self::assertSame($chores, self::rowCount('chores_log'), "chore execution, $skipped: nothing was booked");

			$cycles = self::rowCount('battery_charge_cycles');
			$response = self::send('POST', '/api/batteries/9500/charge', [], ['tracked_time' => $skipped], self::DST_ZONE);
			self::assertSame(400, $response['status'], "battery charge, $skipped: {$response['body']}");
			self::assertSame($cycles, self::rowCount('battery_charge_cycles'), "battery charge, $skipped: nothing was booked");

			$taskId = self::freshTask('WireTaskSkippedHour ' . $skipped);
			$response = self::send('POST', '/api/tasks/' . $taskId . '/complete', [], ['done_time' => $skipped], self::DST_ZONE);
			self::assertSame(400, $response['status'], "task completion, $skipped: {$response['body']}");
			self::assertNull(self::taskDoneTimestamp($taskId), "task completion, $skipped: the task was not completed");
		}
	}

	/**
	 * What the refusal above must not swallow, and what each value is stored as on a server
	 * in America/New_York. The hour either side of the gap is ordinary; the repeated hour at
	 * the other end of the year names the **earlier** instant (01:30 EDT, 05:30Z); an offset
	 * chooses either instant explicitly; and a value carrying an offset names an instant
	 * even when its UTC rendering sits inside the gap window.
	 */
	public function testOnlyTheSkippedHourIsRefusedInADstZone(): void
	{
		$cases = [
			'the hour before the gap' => ['2026-03-08 01:30:00', '2026-03-08T06:30:00.000000Z'],
			'the hour after it' => ['2026-03-08 03:30:00', '2026-03-08T07:30:00.000000Z'],
			'the hour that happens twice, which books the earlier instant' => ['2026-11-01 01:30:00', '2026-11-01T05:30:00.000000Z'],
			'the earlier of the two, named by its offset' => ['2026-11-01T01:30:00-04:00', '2026-11-01T05:30:00.000000Z'],
			'the later of the two, named by its offset' => ['2026-11-01T01:30:00-05:00', '2026-11-01T06:30:00.000000Z'],
			'an instant whose UTC rendering sits in the gap' => ['2026-03-08T02:30:00Z', '2026-03-08T02:30:00.000000Z']
		];

		foreach ($cases as $what => [$sent, $stored])
		{
			$response = self::send('POST', '/api/chores/9501/execute', [], ['tracked_time' => $sent], self::DST_ZONE);
			self::assertSame(200, $response['status'], "$what ($sent): {$response['body']}");
			self::assertSame(
				$stored,
				json_decode($response['body'], true, flags: JSON_THROW_ON_ERROR)['tracked_time'],
				"$what ($sent)"
			);
		}
	}

	/**
	 * The same rule across zones, against the function rather than over HTTP, because the
	 * interesting zones are more numerous than the routes and every one of them would
	 * otherwise be three subprocesses.
	 *
	 * `America/Santiago` is here because its clock jumps at **midnight**, which the HTTP
	 * cases above cannot reach: it makes a *bare date* unbookable, a third rendering the
	 * original report did not name.
	 */
	public function testTheSkippedWallClockRuleHoldsAcrossZones(): void
	{
		$zone = date_default_timezone_get();

		try
		{
			$cases = [
				// zone, value, expected ('' = refused)
				['America/New_York', '2026-03-08 02:30:00', ''],
				['America/New_York', '2026-03-08T02:30:00', ''],
				['America/New_York', '2026-03-08T02:30:00Z', '2026-03-08T02:30:00.000000Z'],
				['America/New_York', '2026-03-08 01:30:00', '2026-03-08T06:30:00.000000Z'],
				['America/New_York', '2026-10-04 14:30:00', '2026-10-04T18:30:00.000000Z'],
				// The repeated hour: the earlier instant. PostgreSQL's own cast would give 06:30Z.
				['America/New_York', '2026-11-01 01:30:00', '2026-11-01T05:30:00.000000Z'],
				// Midnight does not exist on this date here, so neither does the bare date.
				['America/Santiago', '2026-09-06', ''],
				['America/Santiago', '2026-09-06 00:00:00', ''],
				['America/Santiago', '2026-09-06 01:00:00', '2026-09-06T04:00:00.000000Z'],
				// Australia/Lord_Howe shifts by thirty minutes rather than an hour: 02:15 is
				// skipped in October, and 01:45 happens twice in April, where PHP's own reading
				// takes the *later* instant (15:15Z) and this rule takes the earlier.
				['Australia/Lord_Howe', '2026-10-04 02:15:00', ''],
				['Australia/Lord_Howe', '2026-04-05 01:45:00', '2026-04-04T14:45:00.000000Z'],
				// A fractional-hour zone with no DST, and a fraction kept to the microsecond.
				['Asia/Kathmandu', '2026-10-04T14:30:00.123456', '2026-10-04T08:45:00.123456Z'],
				// UTC never skips anything, which is why the suite's own zone could not have
				// found this.
				['UTC', '2026-03-08 02:30:00', '2026-03-08T02:30:00.000000Z'],
				['UTC', '2026-09-06', '2026-09-06T00:00:00.000000Z']
			];

			foreach ($cases as [$in, $value, $expected])
			{
				date_default_timezone_set($in);
				$actual = ParseApiDateTime($value) ?? '';
				self::assertSame($expected, $actual, "$in: $value");
			}
		}
		finally
		{
			// Every later test in this process reads the clock through this.
			date_default_timezone_set($zone);
		}
	}

	/**
	 * All three fields document the same `pattern`, and it is the very string the parser
	 * gates on - `API_DATE_TIME_PATTERN` in helpers/extensions.php, which ParseApiDateTime()
	 * matches a value against before DateTimeImmutable ever sees it.
	 *
	 * That identity is the point. Written as two independent expressions they drift, and
	 * they did: before this was structural, `createFromFormat()` quietly accepted `+0200`,
	 * `+02`, `GMT`, a single-digit hour and a doubled separator space, none of which the
	 * document promised, while the document promised fractional seconds of any length that
	 * PHP's `u` would not parse past six digits.
	 */
	public function testTheDocumentedPatternIsTheOneTheParserGatesOn(): void
	{
		$spec = self::spec();

		foreach (self::timestampFields() as [$path, $field])
		{
			$documented = $spec['paths'][$path]['post']['requestBody']['content']['application/json']['schema']['properties'][$field];

			self::assertSame('string', $documented['type'], "$path $field");
			self::assertArrayNotHasKey('format', $documented, "$path $field is not RFC 3339, so it carries no format");
			self::assertSame(\API_DATE_TIME_PATTERN, $documented['pattern'] ?? null, "$path $field");
		}
	}

	/**
	 * Over every shape the parts below can spell, **nothing the document refuses is
	 * accepted**, and everything it accepts is accepted unless the date or the hour does not
	 * exist.
	 *
	 * The first half is the direction that hurts a caller: a value the server takes but the
	 * document does not describe is a promise nobody made, and a generated client will never
	 * send it. The second half is the gap named in `rightShapeNotATime()` - a regular
	 * expression cannot know February has 28 days - and the assertion is that it is the
	 * *only* gap, rather than a sampled list hoping it is.
	 *
	 * The boundary values are the point of the corpus rather than decoration. The first
	 * version of this test carried no impossible minute, second or offset, and so did not
	 * see that `+99:99` was accepted and read as a hundred-hour offset.
	 *
	 * Against ParseApiDateTime() directly rather than over HTTP: tens of thousands of
	 * requests would be hours of subprocesses to test a pure function. The routes are
	 * covered by the cases above, which do go through the whole stack.
	 */
	public function testNothingTheDocumentedPatternRefusesIsAccepted(): void
	{
		$pattern = '/' . \API_DATE_TIME_PATTERN . '/D';

		// The only values the document accepts and the server does not: a day the month
		// does not have. Every other component is range-bounded in the pattern itself.
		$monthIsShorter = '/^(2026-02-30|2026-02-31|2026-04-31|2026-06-31|2026-09-31|2026-11-31)/';

		$acceptedButUndocumented = [];
		$refusedForAnotherReason = [];
		$total = 0;

		$dates = ['2026-03-04', '2026-12-31', '2026-02-30', '2026-04-31', '2026-13-04', '2026-03-32', '2026-00-04', '2026-03-00'];
		$separators = ['', ' ', 'T', 't', '  '];
		$times = ['05:06:07', '00:00:00', '23:59:59', '24:00:00', '05:60:07', '05:06:60', '05:06', '5:06:07', '050607'];
		$fractions = ['', '.1', '.123456', '.1234567', '.123456789', '.', '.abc'];
		$zones = ['', 'Z', 'z', '+00:00', '+02:00', '-05:30', '+23:59', '-23:59', '+24:00', '+02:60', '+99:99', '+0200', '+02', ' UTC', 'GMT'];

		foreach ($dates as $date)
		{
			foreach ($separators as $separator)
			{
				foreach ($times as $time)
				{
					foreach ($fractions as $fraction)
					{
						foreach ($zones as $zone)
						{
							$value = $separator === '' ? $date : $date . $separator . $time . $fraction . $zone;
							$total++;

							$documented = preg_match($pattern, $value) === 1;
							$accepted = ParseApiDateTime($value) !== null;

							if ($accepted && !$documented)
							{
								$acceptedButUndocumented[] = $value;
							}

							if ($documented && !$accepted && !preg_match($monthIsShorter, $value))
							{
								$refusedForAnotherReason[] = $value;
							}
						}
					}
				}
			}
		}

		self::assertGreaterThan(30000, $total, 'the corpus is the whole cross product, not a subset');
		self::assertSame([], $acceptedButUndocumented, 'accepted without being documented: ' . implode(', ', array_slice($acceptedButUndocumented, 0, 10)));
		self::assertSame([], $refusedForAnotherReason, 'documented and refused for a reason other than the month being shorter than the day given: ' . implode(', ', array_slice($refusedForAnotherReason, 0, 10)));
	}

	/** @return array<array{0: string, 1: string}> */
	private static function timestampFields(): array
	{
		return [
			['/chores/{choreId}/execute', 'tracked_time'],
			['/batteries/{batteryId}/charge', 'tracked_time'],
			['/tasks/{taskId}/complete', 'done_time']
		];
	}

	/**
	 * The three renderings the browser sends. Since ADR-0027's revised decision 2 the
	 * browser shows the viewer's own zone and therefore sends a time with the device's
	 * offset (`moment().format()`); a track_date_only chore still sends a bare date, which
	 * the chore route books at that date's midnight in the server's zone; and the legacy
	 * offset-free rendering is still read in the server's zone for any caller that sends it.
	 */
	public function testTheRenderingsTheBrowserSendsAreAccepted(): void
	{
		$withOffset = self::send('POST', '/api/batteries/9500/charge', [], ['tracked_time' => '2026-03-04T05:06:07+01:00']);
		self::assertSame(200, $withOffset['status'], $withOffset['body']);
		self::assertSame(
			'2026-03-04T04:06:07.000000Z',
			json_decode($withOffset['body'], true, flags: JSON_THROW_ON_ERROR)['tracked_time'],
			'what every timed sender in public/viewjs sends now: the device\'s wall clock with its offset'
		);

		$dateOnly = self::send('POST', '/api/chores/9500/execute', [], ['tracked_time' => '2026-03-04', 'skipped' => false]);
		self::assertSame(200, $dateOnly['status'], $dateOnly['body']);
		self::assertSame(
			self::expectedFor('2026-03-04', null),
			json_decode($dateOnly['body'], true, flags: JSON_THROW_ON_ERROR)['tracked_time'],
			'the rendering choretracking.js sends for a track_date_only chore: the server-zone midnight'
		);

		$legacy = self::send('POST', '/api/batteries/9500/charge', [], ['tracked_time' => '2026-03-04 05:06:07']);
		self::assertSame(200, $legacy['status'], $legacy['body']);
		self::assertSame(
			self::expectedFor('2026-03-04 05:06:07', null),
			json_decode($legacy['body'], true, flags: JSON_THROW_ON_ERROR)['tracked_time'],
			'the offset-free rendering, read in the server\'s zone'
		);
	}

	/**
	 * A generic entity write reads a value bound for an instant column by the same rule as
	 * the three write routes (issue #650): an offset-free value is a wall clock in the
	 * server's zone with the earlier instant in a repeated hour, and a value that is not a
	 * time is refused with 400 naming the field rather than reaching PostgreSQL's own cast.
	 */
	public function testAGenericWriteReadsInstantColumnsByTheSameRule(): void
	{
		$repeated = self::send('PUT', '/api/objects/chores/9501', [], ['rescheduled_date' => '2026-11-01 01:30:00'], self::DST_ZONE);
		self::assertSame(204, $repeated['status'], $repeated['body']);
		self::assertSame('2026-11-01T05:30:00.000000Z', self::get('/api/objects/chores/9501')['rescheduled_date'], 'the earlier instant, not PostgreSQL\'s later one');

		$refused = self::send('PUT', '/api/objects/chores/9501', [], ['rescheduled_date' => '2026-13-01 00:00:00']);
		self::assertSame(400, $refused['status'], $refused['body']);
		self::assertStringContainsString('rescheduled_date', $refused['body']);

		$cleared = self::send('PUT', '/api/objects/chores/9501', [], ['rescheduled_date' => null]);
		self::assertSame(204, $cleared['status'], $cleared['body']);
		self::assertNull(self::get('/api/objects/chores/9501')['rescheduled_date'], 'null is left for the column to take');
	}

	/** A query[] comparison with an instant column compares instants. */
	public function testAQueryFilterOnAnInstantColumnComparesInstants(): void
	{
		$before = self::get('/api/objects/quantity_units?query[]=' . rawurlencode('row_created_timestamp<2999-01-01T00:00:00+02:00'));
		self::assertNotEmpty($before, 'every unit was created before 2999');

		$refused = self::send('GET', '/api/objects/quantity_units?query[]=' . rawurlencode('row_created_timestamp>yesterday'));
		self::assertSame(400, $refused['status'], $refused['body']);
		self::assertStringContainsString('row_created_timestamp', $refused['body']);
	}

	/**
	 * A meal plan section's time is free text. One that is not a clock time cannot become a
	 * timed iCalendar event, and the feed leaves it out rather than failing.
	 */
	public function testTheCalendarFeedSkipsAFreeTextSectionTime(): void
	{
		self::$db->exec("INSERT INTO meal_plan_sections (id, name, sort_number, time_info) VALUES (9650, 'WireFreeText', 1, 'after lunch')");
		self::$db->exec("INSERT INTO meal_plan (id, day, type, note, section_id) VALUES (9650, DATE '2026-10-05', 'note', 'WireFreeTextNote', 9650)");

		try
		{
			$feed = self::send('GET', '/api/calendar/ical');
			self::assertSame(200, $feed['status'], $feed['body']);
			self::assertStringContainsString('BEGIN:VCALENDAR', $feed['body']);
			self::assertStringNotContainsString('WireFreeTextNote', $feed['body']);
		}
		finally
		{
			self::$db->exec('DELETE FROM meal_plan WHERE id = 9650');
			self::$db->exec('DELETE FROM meal_plan_sections WHERE id = 9650');
		}
	}

	/**
	 * Returns the number of rows in the table.
	 */
	private static function rowCount(string $table): int
	{
		return (int)self::$db->query('SELECT count(*) FROM ' . $table)->fetchColumn();
	}

	/**
	 * Returns the task's done_timestamp in the wire rendering, or null when it is not set.
	 */
	private static function taskDoneTimestamp(int $taskId): ?string
	{
		$statement = self::$db->prepare('SELECT done_timestamp FROM tasks WHERE id = ?');
		$statement->execute([$taskId]);
		$value = $statement->fetchColumn();

		return $value === false || $value === null ? null : (Instant::FromDatabase((string)$value) ?? (string)$value);
	}

	// --------------------------------------------------------------------- issue #232

	/**
	 * Checks which union members admit another member's rows in the generic list and single reads; exactly the two documented overlaps are found.
	 */
	public function testTheGenericEntityUnionMembersOverlapOnlyWhereDocumented(): void
	{
		$spec = self::spec();
		$schemas = $spec['components']['schemas'];

		self::assertContains('LocationResolved', self::unionMembers($spec, false), 'the listable entity issue #232 found missing from the union');

		$overlaps = [];
		foreach ([false, true] as $single)
		{
			$members = self::unionMembers($spec, $single);

			foreach ($members as $candidate)
			{
				// What a $candidate row carries: every property it declares. The single read
				// attaches userfields to every entity, so its rows carry that key too.
				$keys = array_keys($schemas[$candidate]['properties']);
				if ($single)
				{
					$keys[] = 'userfields';
				}

				foreach ($members as $other)
				{
					self::assertNotEmpty(
						self::requiredKeys($schemas[$other], $schemas),
						"$other declares no required properties, so it matches any object"
					);

					if ($other !== $candidate && self::admitsKeys($schemas[$other], $keys, $schemas))
					{
						$overlaps[$single ? 'single' : 'list'][] = "$candidate -> $other";
					}
				}
			}
		}

		// A member's own rows also satisfy a member whose required properties are a subset
		// of theirs. Exactly two pairs do (see EXPECTED_OVERLAPS, entity for member).
		$expected = ['ProductBarcode -> ProductBarcodeView', 'UihelperShoppingListItem -> ShoppingListItem'];
		foreach ($overlaps as &$found)
		{
			sort($found);
		}
		unset($found);
		self::assertSame(['list' => $expected, 'single' => $expected], $overlaps);
	}

	/**
	 * The generic POST and PUT request bodies reference GenericEntityWrite instead of the read union.
	 */
	public function testTheWriteBodiesDoNotShareTheReadUnion(): void
	{
		$spec = self::spec();

		// The read members now require properties the server strips from a write body
		// (id, row_created_timestamp) and that a partial PUT has no reason to carry, so the
		// two request bodies name their own schema. See GenericEntityWrite.
		foreach ([['/objects/{entity}', 'post'], ['/objects/{entity}/{objectId}', 'put']] as [$path, $method])
		{
			self::assertSame(
				['$ref' => '#/components/schemas/GenericEntityWrite'],
				$spec['paths'][$path][$method]['requestBody']['content']['application/json']['schema'],
				"$method $path"
			);
		}
	}

	/**
	 * Quantity unit rows carry name_plural and no qu_id_stock, so they cannot decode as a Product, and location rows carry parent_location_id.
	 */
	public function testQuantityUnitsDoNotDecodeAsProducts(): void
	{
		// The concrete loss issue #232 names: name_plural is on no other union member, so a
		// quantity unit read through the generic route carries it and cannot be mistaken
		// for a Product, whose required qu_id_stock it does not have.
		$rows = self::get('/api/objects/quantity_units');
		self::assertNotEmpty($rows);

		foreach ($rows as $row)
		{
			self::assertArrayHasKey('name_plural', $row);
			self::assertArrayNotHasKey('qu_id_stock', $row);
		}

		foreach (self::get('/api/objects/locations') as $row)
		{
			self::assertArrayHasKey('parent_location_id', $row, 'the other field issue #232 names as dropped');
		}
	}

	/**
	 * The member each listable entity that has one is documented as, and the one a client
	 * decodes its rows with. Every entity absent from this map has no member, which is the
	 * loud failure ADR-0027 decision 3 is for. It is also what x-victual-entity-schemas on
	 * both unions must say.
	 *
	 * The first ten are the pairings issue #232 made. The last three were found by issue
	 * #648 satisfying a member that is not theirs and none of their own:
	 *
	 *   stock_log              satisfied StockEntry. It has no `open`, which StockEntry now
	 *                          requires, and it has `transaction_type`, which StockLogEntry
	 *                          requires and nothing else carries.
	 *   product_barcodes_view  satisfied ProductBarcode. It has no row_created_timestamp,
	 *                          which ProductBarcode now requires.
	 *   uihelper_shopping_list satisfied ShoppingListItem. It selects sl.* plus ten joined
	 *                          columns, so UihelperShoppingListItem requires qu_name_plural,
	 *                          which a shopping_list row lacks. The reverse overlap remains
	 *                          (EXPECTED_OVERLAPS).
	 *
	 * Every row is also validated against its member's complete schema.
	 */
	private const UNION_MATCHES = [
		'products' => ['Product'],
		'chores' => ['Chore'],
		'product_barcodes' => ['ProductBarcode'],
		'batteries' => ['Battery'],
		'locations' => ['Location'],
		'quantity_units' => ['QuantityUnit'],
		'shopping_list' => ['ShoppingListItem'],
		'userfields' => ['Userfield'],
		'stock' => ['StockEntry'],
		'locations_resolved' => ['LocationResolved'],
		'stock_log' => ['StockLogEntry'],
		'product_barcodes_view' => ['ProductBarcodeView'],
		'uihelper_shopping_list' => ['UihelperShoppingListItem']
	];

	/**
	 * The only places a row satisfies a member that is not the entity's own, in both unions,
	 * as "entity -> member". A view that selects every column of a table and adds more
	 * satisfies the table's schema too, because `required` is a subset test and nothing
	 * closes the table's schema:
	 *
	 *   product_barcodes       -> ProductBarcodeView: the view's required id, product_id and
	 *                             barcode are all columns of product_barcodes.
	 *   uihelper_shopping_list -> ShoppingListItem: the view is `sl.*` plus ten columns.
	 *
	 * The unions are `anyOf` and the rows carry no type field, so a client decodes with the
	 * member x-victual-entity-schemas maps the requested entity to. `not` and
	 * `additionalProperties: false` would remove these, and swift-openapi-generator supports
	 * neither. A new overlap fails the test; stock_log, product_barcodes_view and
	 * shopping_list match only their own member.
	 */
	private const EXPECTED_OVERLAPS = [
		'product_barcodes -> ProductBarcodeView',
		'uihelper_shopping_list -> ShoppingListItem'
	];

	/**
	 * Entities whose key sets must come off a real response row rather than off the
	 * relation's columns: the three issue #648 is about, and shopping_list, the member
	 * uihelper_shopping_list is a superset of.
	 *
	 * testEveryListableEntityIsMeasuredAgainstTheUnion() below is exhaustive but falls back
	 * to the relation's columns for an entity the fixture leaves empty. These do not fall
	 * back, so the claim the document makes about them rests on responses.
	 */
	private const REAL_ROWS_REQUIRED = ['stock_log', 'product_barcodes_view', 'uihelper_shopping_list', 'shopping_list'];

	/**
	 * Every listable entity, against every member of both unions - the list's items and the
	 * single read - which is the check issue #232's fix needed and did not get.
	 * testTheGenericEntityUnionMembersAreMutuallyExclusive() above compares the members
	 * with each other, and that is all it can see; it cannot see the entities that have no
	 * member and still match one.
	 *
	 * The key set is what a row actually carries: the response's own keys where the fixture
	 * gives the entity a row, and the relation's columns where it does not. Both are checked
	 * against each other wherever both exist, so the fallback is not taken on trust. The
	 * single read attaches userfields to every entity, so its key set has that key too.
	 *
	 * Issue #648's requirement: each entity's own member admits it, and the only other
	 * members an entity satisfies are EXPECTED_OVERLAPS, in either union.
	 */
	public function testEveryListableEntityIsMeasuredAgainstTheUnion(): void
	{
		$spec = self::spec();
		$schemas = $spec['components']['schemas'];

		$columns = self::relationColumns();
		// FieldPolicy::INTERNAL_FIELDS are never sent, whatever the caller holds, so they are
		// not part of what a row of the relation carries on the wire
		foreach (\Victual\Services\FieldPolicy::INTERNAL_FIELDS as $internalEntity => $internalFields)
		{
			if (isset($columns[$internalEntity]))
			{
				$columns[$internalEntity] = array_values(array_diff($columns[$internalEntity], $internalFields));
			}
		}
		$noListing = $schemas['ExposedEntityNoListing']['enum'];
		$keysByEntity = [];
		$rowsByEntity = [];

		foreach ($schemas['ExposedEntity']['enum'] as $entity)
		{
			if (in_array($entity, $noListing, true))
			{
				continue;
			}

			$answer = self::send('GET', "/api/objects/$entity");
			self::assertSame(200, $answer['status'], "/api/objects/$entity answered {$answer['status']}");
			$rows = json_decode($answer['body'], true, flags: JSON_THROW_ON_ERROR);

			self::assertArrayHasKey($entity, $columns, "no relation named $entity");

			if (count($rows) > 0)
			{
				$keys = array_keys($rows[0]);
				$rowsByEntity[$entity] = $rows;

				// Candidacy is read off the first row, so the others have to agree about
				// what keys they carry - a generic read is SELECT *, and a row that
				// disagreed would mean candidacy is a per-row question too.
				foreach ($rows as $index => $other)
				{
					self::assertSame($keys, array_keys($other), "$entity row $index carries different keys");
				}

				// The fallback the empty entities use, checked against the real thing: a
				// row's keys are its relation's columns, plus the userfields map where the
				// entity has userfields. GET /objects/locations narrows its own select.
				$unexpected = array_diff($keys, $columns[$entity], ['userfields']);
				self::assertSame([], array_values($unexpected), "$entity answered keys no column explains");
				if ($entity !== 'locations')
				{
					self::assertSame(
						[],
						array_values(array_diff($columns[$entity], $keys)),
						"$entity has columns its response does not carry, so the column fallback overstates it"
					);
				}
			}
			else
			{
				$keys = $columns[$entity];
			}

			$keysByEntity[$entity] = $keys;
		}

		self::assertSame(
			[],
			array_values(array_diff(self::REAL_ROWS_REQUIRED, array_keys($rowsByEntity))),
			'an entity issue #648 is about was measured off its columns rather than off a response'
		);

		foreach ([false, true] as $single)
		{
			$label = $single ? 'GET /objects/{entity}/{objectId}' : 'GET /objects/{entity}';
			$members = self::unionMembers($spec, $single);
			// LocationResolved has no single read, so it is not a member there and its
			// entity has nothing to match.
			$intended = self::UNION_MATCHES;
			foreach ($intended as $entity => $names)
			{
				$intended[$entity] = array_values(array_intersect($names, $members));
				if ($intended[$entity] === [])
				{
					unset($intended[$entity]);
				}
			}

			$measured = [];
			$incorrect = [];
			foreach ($keysByEntity as $entity => $keys)
			{
				if ($single)
				{
					$keys[] = 'userfields';
				}

				foreach ($members as $member)
				{
					if (!self::admitsKeys($schemas[$member], $keys, $schemas))
					{
						continue;
					}

					$measured[$entity][] = $member;
					if (!in_array($member, $intended[$entity] ?? [], true))
					{
						$incorrect[] = "$entity -> $member";
					}
				}
			}

			// Issue #648: an entity's own member is always among its candidates, and the
			// only candidates that are not its own are the two documented overlaps.
			$missing = [];
			foreach ($intended as $entity => $names)
			{
				foreach ($names as $name)
				{
					if (!in_array($name, $measured[$entity] ?? [], true))
					{
						$missing[] = "$entity -> $name";
					}
				}
			}
			self::assertSame([], $missing, "$label: entities whose own member does not admit them: " . implode(', ', $missing));
			sort($incorrect);
			self::assertSame(self::EXPECTED_OVERLAPS, $incorrect, "$label: entities that match a member that is not theirs");

			foreach (['stock_log', 'product_barcodes_view', 'shopping_list'] as $exclusive)
			{
				self::assertSame(self::UNION_MATCHES[$exclusive], $measured[$exclusive], "$label: $exclusive matches only its own member");
			}

			// The map a client decodes by names the entity's own member, for exactly the
			// entities that have one, and each is a member of this union.
			self::assertSame(
				array_map(fn (array $names) => $names[0], $intended),
				self::unionSchema($spec, $single)['x-victual-entity-schemas'],
				"$label: x-victual-entity-schemas"
			);
			foreach (self::unionSchema($spec, $single)['x-victual-entity-schemas'] as $entity => $name)
			{
				self::assertContains($name, $members, "$label: $entity maps to a schema that is not a member");
			}

			// Nothing that has no member matches one.
			self::assertSame([], array_values(array_diff(array_keys($measured), array_keys($intended))), $label);
		}

		$failures = [];
		foreach ($rowsByEntity as $entity => $rows)
		{
			foreach (self::UNION_MATCHES[$entity] ?? [] as $member)
			{
				foreach ($rows as $index => $row)
				{
					foreach (self::validateAgainstMember($row, $member) as $reason)
					{
						$failures[] = "$entity row $index against $member: $reason";
					}
				}
			}
		}
		self::assertSame([], $failures, implode("\n", $failures));
	}

	/**
	 * The single read answers every entity the single union maps to a member, and what it
	 * answers - userfields included - validates against that member. An entity the fixture
	 * leaves empty is skipped, except those REAL_ROWS_REQUIRED names.
	 */
	public function testTheSingleReadOfEveryMappedEntityValidatesAgainstItsMember(): void
	{
		$map = self::unionSchema(self::spec(), true)['x-victual-entity-schemas'];
		self::assertNotSame([], $map);

		$failures = [];
		$checked = [];
		foreach ($map as $entity => $member)
		{
			$rows = self::get("/api/objects/$entity");
			if ($rows === [])
			{
				self::assertNotContains($entity, self::REAL_ROWS_REQUIRED, "the fixture leaves $entity empty");
				continue;
			}

			$answer = self::send('GET', "/api/objects/$entity/{$rows[0]['id']}");
			self::assertSame(200, $answer['status'], "/api/objects/$entity/{$rows[0]['id']} answered {$answer['status']}");
			$body = json_decode($answer['body'], false, flags: JSON_THROW_ON_ERROR);
			$checked[] = $entity;

			foreach (self::validateAgainstMember($body, $member) as $error)
			{
				$failures[] = "$entity/{$rows[0]['id']} against $member: $error";
			}
		}
		self::assertSame([], array_values(array_diff(self::REAL_ROWS_REQUIRED, $checked)));
		self::assertSame([], $failures, implode("\n", $failures));
	}

	/**
	 * The member names of the GET /objects/{entity} union (the list's `items.anyOf`) or of
	 * the GET /objects/{entity}/{objectId} union, in document order.
	 *
	 * @return string[]
	 */
	private static function unionSchema(array $spec, bool $single): array
	{
		$schema = $spec['paths'][$single ? '/objects/{entity}/{objectId}' : '/objects/{entity}']['get']['responses']['200']['content']['application/json']['schema'];

		return $single ? $schema : $schema['items'];
	}

	/**
	 * Returns the schema names in the anyOf union of the generic entity read, for the single read or the list.
	 */
	private static function unionMembers(array $spec, bool $single): array
	{
		$schema = $spec['paths'][$single ? '/objects/{entity}/{objectId}' : '/objects/{entity}']['get']['responses']['200']['content']['application/json']['schema'];

		return array_map(
			fn (array $ref) => substr($ref['$ref'], strlen('#/components/schemas/')),
			($single ? $schema : $schema['items'])['anyOf']
		);
	}

	/**
	 * The `required` keys of a schema, followed through $ref and allOf. Nothing else
	 * about it: no `not`, no closure. That is the rule a Codable client applies.
	 *
	 * @return string[]
	 */
	private static function requiredKeys(array $schema, array $schemas): array
	{
		while (isset($schema['$ref']))
		{
			$schema = $schemas[substr($schema['$ref'], strlen('#/components/schemas/'))];
		}

		$required = $schema['required'] ?? [];
		foreach ($schema['allOf'] ?? [] as $part)
		{
			$required = array_merge($required, self::requiredKeys($part, $schemas));
		}

		return array_values(array_unique($required));
	}

	/**
	 * Whether an object carrying exactly $keys is a candidate for $schema: it carries every
	 * required key, and the closure holds. The closure is what a validating client applies
	 * beyond `required` - `not` (the negated schema must not admit the keys), `allOf` (all),
	 * `anyOf` (any), `oneOf` (exactly one) and `additionalProperties: false` (every key
	 * declared). Types are not modelled: this decides candidacy, which is a question about
	 * keys; the types are Opis's to check on the real rows.
	 *
	 * @param string[] $keys
	 */
	private static function admitsKeys(array $schema, array $keys, array $schemas, int $depth = 0): bool
	{
		self::assertLessThan(30, $depth, 'a schema reference cycle');

		while (isset($schema['$ref']))
		{
			$schema = $schemas[substr($schema['$ref'], strlen('#/components/schemas/'))];
		}

		if (array_diff($schema['required'] ?? [], $keys) !== [])
		{
			return false;
		}

		foreach ($schema['allOf'] ?? [] as $part)
		{
			if (!self::admitsKeys($part, $keys, $schemas, $depth + 1))
			{
				return false;
			}
		}

		if (isset($schema['anyOf']))
		{
			$any = false;
			foreach ($schema['anyOf'] as $part)
			{
				$any = $any || self::admitsKeys($part, $keys, $schemas, $depth + 1);
			}
			if (!$any)
			{
				return false;
			}
		}

		if (isset($schema['oneOf']))
		{
			$matching = 0;
			foreach ($schema['oneOf'] as $part)
			{
				$matching += self::admitsKeys($part, $keys, $schemas, $depth + 1) ? 1 : 0;
			}
			if ($matching !== 1)
			{
				return false;
			}
		}

		if (isset($schema['not']) && self::admitsKeys($schema['not'], $keys, $schemas, $depth + 1))
		{
			return false;
		}

		if (($schema['additionalProperties'] ?? true) === false
			&& array_diff($keys, array_keys($schema['properties'] ?? [])) !== [])
		{
			return false;
		}

		return true;
	}

	/**
	 * The columns of every relation in the test schema, keyed by relation name. Views are
	 * included, which is most of what is listable.
	 *
	 * @return array<string,string[]>
	 */
	private static function relationColumns(): array
	{
		$statement = self::$db->prepare(
			'SELECT table_name, column_name FROM information_schema.columns '
			. 'WHERE table_schema = ? ORDER BY table_name, ordinal_position'
		);
		$statement->execute([self::Schema()]);

		$columns = [];
		foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row)
		{
			$columns[$row['table_name']][] = $row['column_name'];
		}

		return $columns;
	}

	/**
	 * Validates $row against the member schema $member, returning every leaf validation error.
	 * An empty list means the entire response is valid.
	 *
	 * `allowDefaults` is turned off deliberately. Opis, left alone, drops a property from
	 * `required` when that property declares a `default` and then writes the default into
	 * the caller's data - so `Battery.charge_interval_days` would be treated as optional and
	 * a row without it would validate. A generated client does neither, and a measurement
	 * that models the client has to say so.
	 */
	private static function validateAgainstMember(array|object $row, string $member): array
	{
		static $document = null;
		if ($document === null)
		{
			$document = json_decode(file_get_contents(VICTUAL_ROOT_PATH . '/victual.openapi.json'), false, flags: JSON_THROW_ON_ERROR);
		}

		$validator = new \Opis\JsonSchema\Validator();
		$validator->parser()->setOption('allowDefaults', false);
		$validator->setMaxErrors(PHP_INT_MAX);
		$validator->setStopAtFirstError(false);

		// Keep JSON objects distinct from lists and resolve nested component references.
		// Defaults are disabled so validation cannot change the response.
		$result = $validator->validate(
			json_decode(json_encode($row), false),
			(object)['components' => $document->components, '$ref' => '#/components/schemas/' . $member]
		);

		if ($result->isValid())
		{
			return [];
		}

		$failures = [];
		$visit = function ($error) use (&$visit, &$failures): void
		{
			if ($error->subErrors())
			{
				foreach ($error->subErrors() as $child)
				{
					$visit($child);
				}
				return;
			}
			$failures[] = (implode('/', $error->data()->fullPath()) ?: '<root>') . ': ' . $error->keyword();
		};
		$visit($result->error());
		return $failures;
	}

	/** Base-column response projections audited against the migrated PostgreSQL schema. */
	private const COLUMN_SCHEMAS = [
		'Product' => 'products',
		'ProductWithoutUserfields' => 'products',
		'QuantityUnit' => 'quantity_units',
		'Location' => 'locations',
		'StorageClass' => 'storage_classes',
		'ShoppingLocation' => 'shopping_locations',
		'StockEntry' => 'stock',
		'ProductBarcode' => 'product_barcodes',
		'Userfield' => 'userfields',
		'User' => 'users',
		'UserDto' => 'users',
		'ShoppingListItem' => 'shopping_list',
		'Battery' => 'batteries',
		'BatteryChargeCycleEntry' => 'battery_charge_cycles',
		'Chore' => 'chores',
		'ChoreLogEntry' => 'chores_log',
		'StockLogEntry' => 'stock_log',
		'Task' => 'tasks',
		'TaskCategory' => 'task_categories',
		'CurrentTaskResponse' => 'tasks',
		'Role' => 'roles',
	];

	/**
	 * For each response schema mapped to a table, every property that has a column is declared nullable exactly when the migrated column is nullable.
	 */
	public function testResponseColumnNullabilityMatchesTheMigratedSchema(): void
	{
		$statement = self::$db->prepare('SELECT table_name, column_name, is_nullable FROM information_schema.columns WHERE table_schema = ?');
		$statement->execute([self::Schema()]);
		$columns = [];
		foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $column)
		{
			$columns[$column['table_name']][$column['column_name']] = $column['is_nullable'] === 'YES';
		}
		$failures = [];
		foreach (self::COLUMN_SCHEMAS as $schema => $table)
		{
			foreach (self::spec()['components']['schemas'][$schema]['properties'] as $name => $property)
			{
				if (!array_key_exists($name, $columns[$table]) || !isset($property['type']))
				{
					continue;
				}
				$nullable = match (true)
				{
					// Both BEFORE triggers replace a null start_date before it can be stored.
					$schema === 'Chore' && $name === 'start_date' => false,
					// Humans omit this field. Agent requests and responses never send it as null.
					$table === 'users' && $name === 'administrator_id' => false,
					default => $columns[$table][$name]
				};
				if ($nullable !== in_array('null', (array)$property['type'], true))
				{
					$failures[] = "$schema.$name: $table.$name nullable=" . (int)$nullable;
				}
			}
		}
		self::assertSame([], $failures, implode("\n", $failures));
	}

	/**
	 * Setting every nullable property of ten entities to NULL inside a rolled-back transaction still produces rows that validate against their response schemas.
	 */
	public function testExplicitNullColumnsValidateAgainstResponseSchemas(): void
	{
		$failures = [];
		self::$db->beginTransaction();
		try
		{
			self::$db->exec("INSERT INTO product_barcodes (id, product_id, barcode) VALUES (9599, 9500, 'nullable-contract')");
			foreach ([
				'Product' => ['products', 9500], 'Chore' => ['chores', 9500],
				'Task' => ['tasks', 9500], 'ProductBarcode' => ['product_barcodes', 9599],
				'StockEntry' => ['stock', 9500], 'QuantityUnit' => ['quantity_units', 9500],
				'Location' => ['locations', 9500], 'Userfield' => ['userfields', 9500],
				'ShoppingListItem' => ['shopping_list', 9500], 'Battery' => ['batteries', 9500],
			] as $schema => [$table, $id])
			{
				$assignments = [];
				foreach (self::spec()['components']['schemas'][$schema]['properties'] as $name => $property)
				{
					if (in_array('null', (array)($property['type'] ?? []), true))
					{
						$assignments[] = '"' . $name . '" = NULL';
					}
				}
				self::$db->exec('UPDATE "' . $table . '" SET ' . implode(', ', $assignments) . ' WHERE id = ' . $id);
				// Read uncommitted fixtures on this connection and apply the wire conversion.
				// The HTTP tests above cover the controller and synthetic userfields.
				$row = self::$db->query('SELECT * FROM "' . $table . '" WHERE id = ' . $id)->fetch(PDO::FETCH_ASSOC);
				$row = WireBooleans::Coerce($table, $row);
				foreach (self::validateAgainstMember($row, $schema) as $error)
				{
					$failures[] = "$schema: $error";
				}
			}
		}
		finally
		{
			self::$db->rollBack();
		}
		self::assertSame([], $failures, implode("\n", $failures));
	}

	/**
	 * Validating a product row with three required properties nulled reports exactly those three type errors.
	 */
	public function testValidationReportsEveryInvalidProperty(): void
	{
		$row = self::get('/api/objects/products/9500');
		$row['userfields'] = (object)$row['userfields'];
		$row['name'] = null;
		$row['qu_id_stock'] = null;
		$row['location_id'] = null;
		$errors = self::validateAgainstMember($row, 'Product');
		sort($errors);
		self::assertSame(['location_id: type', 'name: type', 'qu_id_stock: type'], $errors);
	}

	/**
	 * Every single-object read of each mapped entity returns userfields as an object and validates against its schema.
	 */
	public function testServedSingleObjectsValidateWithEmptyUserfields(): void
	{
		$failures = [];
		foreach (self::COLUMN_SCHEMAS as $schema => $entity)
		{
			if (!isset(self::spec()['components']['schemas'][$schema]['properties']['userfields']))
			{
				continue;
			}
			foreach (self::get("/api/objects/$entity") as $row)
			{
				$answer = self::send('GET', "/api/objects/$entity/{$row['id']}");
				self::assertSame(200, $answer['status']);
				$body = json_decode($answer['body'], false, flags: JSON_THROW_ON_ERROR);
				self::assertInstanceOf(\stdClass::class, $body->userfields);
				foreach (self::validateAgainstMember($body, $schema) as $error)
				{
					$failures[] = "$schema id {$row['id']}: $error";
				}
			}
		}
		self::assertSame([], $failures, implode("\n", $failures));
	}

	/**
	 * Storage class temperatures come back as numbers or null, with fractions and zero preserved, on both the list and the single read, and the rows validate against StorageClass.
	 */
	public function testStorageClassTemperaturesAreNumbersOrNullOnBothReads(): void
	{
		self::$db->exec("INSERT INTO storage_classes (id, name, min_temp_c, max_temp_c) VALUES
			(9580, 'Wire temperature fractions', -18.25, 4.75),
			(9581, 'Wire temperature zero', 0, NULL),
			(9582, 'Wire temperature unset', NULL, 0)");
		try
		{
			$rows = array_column(self::get('/api/objects/storage_classes'), null, 'id');
			foreach ([9580 => [-18.25, 4.75], 9581 => [0, null], 9582 => [null, 0]] as $id => $expected)
			{
				foreach ([$rows[$id], self::get("/api/objects/storage_classes/$id")] as $row)
				{
					foreach (['min_temp_c', 'max_temp_c'] as $index => $column)
					{
						self::assertSame($expected[$index], $row[$column], "$id.$column");
					}
					self::assertIsInt($row['treats_as_freezer']);
					self::assertIsInt($row['sort_order']);
					if (array_key_exists('userfields', $row))
					{
						$row['userfields'] = (object)$row['userfields'];
					}
					self::assertSame([], self::validateAgainstMember($row, 'StorageClass'));
				}
			}
		}
		finally
		{
			self::$db->exec('DELETE FROM storage_classes WHERE id BETWEEN 9580 AND 9582');
		}
	}

	/**
	 * The location and default consume location in product details carry parent_location_id and validate against the Location and ProductDetailsResponse schemas.
	 */
	public function testProductDetailsLocationsIncludeTheirParent(): void
	{
		self::$db->exec("INSERT INTO locations (id, name, parent_location_id) VALUES (9580, 'Wire child shelf', 9500)");
		self::$db->exec("INSERT INTO products (id, name, location_id, qu_id_purchase, qu_id_stock, default_consume_location_id)
			VALUES (9580, 'Wire nested location product', 9580, 9500, 9500, 9500)");
		try
		{
			foreach ([[9580, 9500], [9500, 9580]] as [$location, $consumeLocation])
			{
				self::$db->exec("UPDATE products SET location_id = $location, default_consume_location_id = $consumeLocation WHERE id = 9580");
				$body = self::get('/api/stock/products/9580');
				foreach (['location' => $location, 'default_consume_location' => $consumeLocation] as $key => $id)
				{
					self::assertArrayHasKey('parent_location_id', $body[$key]);
					self::assertSame($id === 9580 ? 9500 : null, $body[$key]['parent_location_id']);
					self::assertSame([], self::validateAgainstMember($body[$key], 'Location'));
				}
				self::assertSame([], self::validateAgainstMember($body, 'ProductDetailsResponse'));
			}
		}
		finally
		{
			self::$db->exec('DELETE FROM products WHERE id = 9580');
			self::$db->exec('DELETE FROM locations WHERE id = 9580');
		}
	}

	/**
	 * The product, chore, battery, task and stock domain responses validate against their schemas, including nullable history and assignment fields.
	 */
	public function testDomainResponsesValidateNullableHistoryAndAssignments(): void
	{
		$failures = [];
		foreach ([
			'/api/stock/products/9500' => ['ProductDetailsResponse', false],
			'/api/chores/9500' => ['ChoreDetailsResponse', false],
			'/api/batteries/9500' => ['BatteryDetailsResponse', false],
			'/api/chores' => ['CurrentChoreResponse', true],
			'/api/batteries' => ['CurrentBatteryResponse', true],
			'/api/stock' => ['CurrentStockResponse', true],
			'/api/tasks' => ['CurrentTaskResponse', true],
		] as $path => [$schema, $list])
		{
			$answer = self::send('GET', $path);
			self::assertSame(200, $answer['status'], $path);
			$body = json_decode($answer['body'], false, flags: JSON_THROW_ON_ERROR);
			foreach ($list ? $body : [$body] as $index => $row)
			{
				foreach (self::validateAgainstMember($row, $schema) as $error)
				{
					$failures[] = "$path row $index: $error";
				}
			}
		}
		self::assertSame([], $failures, implode("\n", $failures));
	}

	/** Battery details and the current list agree on schedule facts while retaining their own row shapes. */
	public function testBatteryReadHistoryAndCurrentList(): void
	{
		self::$db->exec(<<<'SQL'
			INSERT INTO batteries (id, name, active, charge_interval_days, description, row_created_timestamp) VALUES
				(19000, 'Z timed battery', 1, 1, 'Schedule fixture', '2026-03-07 21:00:00+00'),
				(19001, 'A unused battery', 1, 5, NULL, '2026-03-07 21:00:00+00'),
				(19002, 'No schedule battery', 1, 0, NULL, '2026-03-07 21:00:00+00'),
				(19003, 'Inactive battery', 0, 0, NULL, '2026-03-07 21:00:00+00');
			INSERT INTO battery_charge_cycles (battery_id, tracked_time, undone) VALUES
				(19000, '2026-03-07 20:30:00.123456-05', 0),
				(19000, '2026-03-06 20:30:00-05', 0),
				(19000, NULL, 0),
				(19000, '2026-03-09 20:30:00-04', 1),
				(19003, '2026-03-07 21:00:00+00', 0);
			SQL);

		try
		{
			$battery = [
				'id' => 19000,
				'name' => 'Z timed battery',
				'description' => 'Schedule fixture',
				'used_in' => null,
				'charge_interval_days' => 1,
				'row_created_timestamp' => '2026-03-07T21:00:00.000000Z',
				'active' => 1,
				'import_epoch' => (int)self::$db->query('SELECT epoch FROM label_import_state WHERE id = 1')->fetchColumn(),
			];
			$lastCharged = '2026-03-08T01:30:00.123456Z';
			// One local calendar day across the spring-forward transition is 23 hours.
			$nextCharge = '2026-03-09T00:30:00.123456Z';
			$detail = self::send('GET', '/api/batteries/19000', [], null, self::DST_ZONE);
			self::assertSame(200, $detail['status'], $detail['body']);
			self::assertSame([
				'battery' => $battery,
				'last_charged' => $lastCharged,
				'charge_cycles_count' => 3,
				'next_estimated_charge_time' => $nextCharge,
			], json_decode($detail['body'], true, flags: JSON_THROW_ON_ERROR));

			$neverDue = '2999-12-31T23:59:59.000000Z';
			foreach ([19001 => [0, null, null], 19002 => [0, null, $neverDue], 19003 => [1, '2026-03-07T21:00:00.000000Z', null]] as $id => [$count, $last, $next])
			{
				$detail = self::get('/api/batteries/' . $id);
				self::assertSame($id, $detail['battery']['id']);
				self::assertSame($count, $detail['charge_cycles_count']);
				self::assertSame($last, $detail['last_charged']);
				self::assertSame($next, $detail['next_estimated_charge_time']);
			}

			$current = self::send('GET', '/api/batteries', [], null, self::DST_ZONE);
			self::assertSame(200, $current['status'], $current['body']);
			$rows = json_decode($current['body'], true, flags: JSON_THROW_ON_ERROR);
			self::assertSame(self::$db->query('SELECT battery_id FROM batteries_current')->fetchAll(PDO::FETCH_COLUMN), array_column($rows, 'battery_id'));
			$byId = array_column($rows, null, 'battery_id');
			self::assertSame([
				'id' => 19000,
				'battery_id' => 19000,
				'last_tracked_time' => $lastCharged,
				'next_estimated_charge_time' => $nextCharge,
				'battery' => $battery,
			], $byId[19000]);
			self::assertNull($byId[19001]['next_estimated_charge_time']);
			self::assertSame($neverDue, $byId[19002]['next_estimated_charge_time']);
			self::assertArrayNotHasKey(19003, $byId);

			$page = self::get('/api/batteries?query%5B%5D=battery_id%3E%3D19000&order=battery_id:desc&limit=2');
			self::assertSame([19002, 19001], array_column($page, 'battery_id'));
			foreach ($page as $row)
			{
				self::assertArrayNotHasKey('battery', $row);
			}
		}
		finally
		{
			self::$db->exec('DELETE FROM batteries WHERE id BETWEEN 19000 AND 19003');
		}
	}

	/** A missing battery and a caller without BATTERIES_VIEW retain their respective refusals. */
	public function testBatteryReadRefusals(): void
	{
		$missing = self::send('GET', '/api/batteries/19999');
		self::assertSame(400, $missing['status'], $missing['body']);
		self::assertSame(['error_message' => 'Battery does not exist'], json_decode($missing['body'], true, flags: JSON_THROW_ON_ERROR));

		foreach (['/api/batteries', '/api/batteries/9500'] as $path)
		{
			$refused = self::sendAs(self::$masterDataKey, 'GET', $path);
			self::assertSame(403, $refused['status'], $refused['body']);
			self::assertStringNotContainsString('WireBattery', $refused['body']);
		}
	}

	// --------------------------------------------------------------------- issue #233

	/**
	 * The document describes the current-user response as an array of UserDto, and the route returns an array whose first element is the calling user.
	 */
	public function testCurrentUserIsDocumentedAsTheArrayItReturns(): void
	{
		$documented = self::spec()['paths']['/user']['get']['responses']['200']['content']['application/json']['schema'];

		self::assertSame('array', $documented['type']);
		self::assertSame('#/components/schemas/UserDto', $documented['items']['$ref']);

		$body = self::get('/api/user');
		self::assertIsArray($body);
		self::assertArrayHasKey(0, $body, 'the response is a JSON array, not an object');
		self::assertSame(9500, $body[0]['id']);
		self::assertArrayHasKey('username', $body[0]);
		self::assertArrayNotHasKey('kind', $body[0]);
		self::assertArrayNotHasKey('administrator_id', $body[0]);
		self::assertSame([], self::validateAgainstMember($body[0], 'UserDto'));
	}

	public function testAgentFieldsTravelTogetherOnTheUserListAndTheAgentsOwnKey(): void
	{
		$agent = ['username' => 'wire-agent', 'kind' => 'agent'];
		self::assertSame([], self::validateAgainstMember($agent, 'User'));
		foreach (['password', 'password_base64'] as $field)
		{
			self::assertNotEmpty(self::validateAgainstMember($agent + [$field => ''], 'User'));
		}
		$created = self::send('POST', '/api/users', [], $agent);
		self::assertSame(204, $created['status'], $created['body']);
		try
		{
			$users = array_column(self::get('/api/users'), null, 'username');
			self::assertArrayNotHasKey('kind', $users['wire-contract']);
			self::assertArrayNotHasKey('administrator_id', $users['wire-contract']);
			$row = $users['wire-agent'];
			self::assertSame('agent', $row['kind']);
			self::assertSame(9500, $row['administrator_id']);
			self::assertSame([], self::validateAgainstMember($row, 'UserDto'));
			foreach (['kind', 'administrator_id'] as $field)
			{
				$incomplete = $row;
				unset($incomplete[$field]);
				self::assertNotEmpty(self::validateAgainstMember($incomplete, 'UserDto'));
			}
			self::assertNotEmpty(self::validateAgainstMember(['administrator_id' => null] + $row, 'UserDto'));

			$current = self::sendAs(self::issueKey($row['id']), 'GET', '/api/user');
			self::assertSame(200, $current['status'], $current['body']);
			self::assertEquals([$row], json_decode($current['body'], true, flags: JSON_THROW_ON_ERROR));
		}
		finally
		{
			self::$db->exec("DELETE FROM api_keys WHERE user_id IN (SELECT id FROM users WHERE username = 'wire-agent')");
			self::$db->exec("DELETE FROM users WHERE username = 'wire-agent'");
		}
	}

	// --------------------------------------------- the schemas no path references

	/**
	 * Every schema in `components/schemas` that nothing outside `components/schemas`
	 * references, and why each one is there.
	 *
	 * The measurement is reachability, seeded from the whole document except
	 * `components/schemas` - `paths` alone is not the seed, because `components/parameters`
	 * carries `$ref`s of its own and because the paths name *derived* enums
	 * (`ExposedEntity_NotIncludingNotListable`) rather than the base vocabularies those are
	 * computed from. testEveryUnreferencedSchemaIsClassified() runs that walk and requires
	 * the answer to be exactly the keys below.
	 *
	 * A `$ref` is not the only way a schema can be load-bearing, which is the whole reason
	 * this table exists rather than a rule that unreferenced means dead. There are three
	 * honest ways to be here and one dishonest one, and the dishonest one - nothing renders
	 * the rows and no vocabulary reads them - is not a category: `StockJournal` was that,
	 * and it was deleted (testTheDeadJournalSchemasStayDeleted()), as were `ApiKey` and
	 * `Session` (testTheCredentialSchemasStayDeleted()).
	 *
	 *   'legacy'    - deprecated metadata served for compatibility with older clients.
	 *   'runtime'   - PHP reads the schema out of the document at request time, so the
	 *                 reference is a property lookup rather than a `$ref` and no walk over
	 *                 the JSON can see it. Proven by
	 *                 testTheRuntimeVocabulariesAreReadByTheApplication().
	 *   'served:x'  - `GET /objects/x` answers rows of exactly this shape today. The schema
	 *                 is simply not one of the ten members of that route's undiscriminated
	 *                 union, which the union's own description states is deliberate: an
	 *                 entity with no member is "undocumented rather than absent". Proven by
	 *                 testTheServedSchemasAreAnsweredByTheGenericEntityRoute().
	 *   'dev-only'  - the application renders this body, but only in `dev`. Proven by
	 *                 testServerErrorsUseProductionAndDevelopmentShapes().
	 *
	 * Adding a row is not a way to keep a schema. Each value is a claim with a test behind
	 * it, and a new schema that no path references has to make one of those claims true.
	 */
	private const UNREFERENCED_SCHEMAS = [
		'Error500' => 'dev-only',
		'ExposedEntity' => 'runtime',
		'ExposedEntityEditRequiresAdmin' => 'legacy',
		'ExposedEntityNoDelete' => 'runtime',
		'ExposedEntityNoEdit' => 'runtime',
		'ExposedEntityNoListing' => 'runtime',
		'ProductGroupResolved' => 'served:product_groups_resolved',
		'StorageClass' => 'served:storage_classes',
		'StringEnumTemplate' => 'runtime',
		'Task' => 'served:tasks'
	];

	/**
	 * The walk itself, so the set cannot grow in silence. A schema that stops being
	 * referenced fails here until someone says which of the three kinds it is, and a
	 * classified schema that is deleted fails here too.
	 */
	public function testEveryUnreferencedSchemaIsClassified(): void
	{
		$spec = self::spec();
		$schemas = $spec['components']['schemas'];

		$seed = array_diff_key($spec, ['components' => null])
			+ ['components' => array_diff_key($spec['components'], ['schemas' => null])];

		$reached = [];
		$pending = self::schemaRefsIn($seed);
		while ($pending !== [])
		{
			$name = array_pop($pending);
			if (isset($reached[$name]) || !isset($schemas[$name]))
			{
				continue;
			}

			$reached[$name] = true;
			$pending = array_merge($pending, self::schemaRefsIn($schemas[$name]));
		}

		$unreferenced = array_values(array_diff(array_keys($schemas), array_keys($reached)));
		sort($unreferenced);
		$classified = array_keys(self::UNREFERENCED_SCHEMAS);
		sort($classified);

		self::assertSame(
			$classified,
			$unreferenced,
			'the set of schemas no path references changed. A new one needs a row in '
				. 'UNREFERENCED_SCHEMAS naming which kind it is, and a removed one needs its row gone.'
		);
	}

	/**
	 * Every "#/components/schemas/X" appearing anywhere in the given node.
	 *
	 * @param mixed $node
	 * @return string[]
	 */
	private static function schemaRefsIn($node): array
	{
		$matches = [];
		preg_match_all(
			'~"#/components/schemas/([A-Za-z0-9_.-]+)"~',
			json_encode($node, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
			$matches
		);

		return array_values(array_unique($matches[1]));
	}

	/**
	 * The six vocabularies PHP reads out of the document at request time.
	 *
	 * Five of them - `StringEnumTemplate` and the four `ExposedEntity*` lists -
	 * are read by `OpenApiController::DocumentationSpec()`, which derives the four
	 * `ExposedEntity_*` enums the paths actually reference. Deriving them here from the
	 * committed document and comparing against what the route serves is what makes the
	 * reading observable: each derived enum subtracts a different one of the exclusion
	 * lists, and all four start from the template's own single empty member, so a
	 * vocabulary that had been deleted would show up as a wrong enum rather than as a
	 * missing file.
	 *
	 * The deprecated definition enum remains on the wire for older clients. The two
	 * types it names have individual operation permissions under ADMIN (plan 42).
	 */
	public function testTheRuntimeVocabulariesAreReadByTheApplication(): void
	{
		$committed = self::spec()['components']['schemas'];
		$answer = self::send('GET', '/api/openapi/specification');
		self::assertSame(200, $answer['status'], "the specification route answered {$answer['status']}");
		$served = json_decode($answer['body'], true, flags: JSON_THROW_ON_ERROR)['components']['schemas'];

		$template = $committed['StringEnumTemplate']['enum'];
		self::assertSame([''], $template, 'the template is the empty seed every derived enum is cloned from');

		foreach ([
			'ExposedEntity_NotIncludingNotEditable' => 'ExposedEntityNoEdit',
			'ExposedEntity_NotIncludingNotDeletable' => 'ExposedEntityNoDelete',
			'ExposedEntity_NotIncludingNotListable' => 'ExposedEntityNoListing'
		] as $derived => $excluded)
		{
			// The template's "" is a seed the controller empties, not a member (issue #799).
			$expected = array_values(array_diff($committed['ExposedEntity']['enum'], $committed[$excluded]['enum']));
			sort($expected);

			self::assertSame($expected, $served[$derived]['enum'], "$derived is not $excluded subtracted from ExposedEntity");
		}

		// The user-entity variant reads the userfields service rather than an exclusion list.
		// OpenApiDocumentTest pins its exact members; here it only has to be a clone of the
		// template's shape with the template's placeholder emptied.
		self::assertSame(
			$committed['StringEnumTemplate']['type'],
			$served['ExposedEntity_IncludingUserEntities']['type'],
			'ExposedEntity_IncludingUserEntities was not cloned from StringEnumTemplate'
		);
		self::assertNotContains('', $served['ExposedEntity_IncludingUserEntities']['enum']);

		self::assertTrue($served['ExposedEntityEditRequiresAdmin']['deprecated']);
		$editRequiresAdmin = $committed['ExposedEntityEditRequiresAdmin']['enum'];
		self::assertSame(['userfields', 'userentities'], $editRequiresAdmin);

		$refused = self::sendAs(self::$masterDataKey, 'POST', '/api/objects/userfields', [], [
			'entity' => 'products', 'name' => 'gate_probe', 'caption' => 'Gate probe', 'type' => 'text'
		]);
		self::assertSame(403, $refused['status'], "a non-admin writing userfields was answered {$refused['status']}: {$refused['body']}");

		// Not tasks: ADR-0043 decision 7 moved task create and edit to TASKS, which MASTER_DATA_EDIT
		// does not resolve. Task categories are still gated by MASTER_DATA_EDIT alone.
		$allowed = self::sendAs(self::$masterDataKey, 'POST', '/api/objects/task_categories', [], ['name' => 'GateProbeTaskCategory']);
		self::assertSame(200, $allowed['status'], "the same caller writing an ungated entity was answered {$allowed['status']}: {$allowed['body']}");
	}

	/**
	 * The three schemas that describe rows `GET /objects/{entity}` answers today and that
	 * are simply not members of its union.
	 *
	 * Checked against a real response rather than against the relation's columns, and in
	 * both directions: every property the schema declares is a key the row carries, and
	 * every key the row carries is a property the schema declares. That is the claim a
	 * reader of UNREFERENCED_SCHEMAS would otherwise have to take on trust, and it is the
	 * one that would quietly stop being true if a column were added to one of these
	 * relations without the schema following it.
	 *
	 * `userfields` is excused in both forms, for two different reasons. The generic list
	 * does not attach the userfields map at all, so a schema that documents it - `Task` and
	 * `StorageClass` do, being base tables - is not contradicted by a list row without it.
	 * The single-object read attaches it to *every* entity, views included, so
	 * `ProductGroupResolved` carries a key it does not document. That is the convention the
	 * document already follows everywhere - `LocationResolved` and
	 * `ProductSubstitutionResolved` omit `userfields` too, and both are union members - so
	 * it is a question about the single read's shape rather than about this table, and
	 * deciding it here would change two schemas issue #232 pinned.
	 */
	public function testTheServedSchemasAreAnsweredByTheGenericEntityRoute(): void
	{
		$schemas = self::spec()['components']['schemas'];

		foreach (self::UNREFERENCED_SCHEMAS as $schema => $kind)
		{
			if (!str_starts_with($kind, 'served:'))
			{
				continue;
			}

			$entity = substr($kind, strlen('served:'));
			$documented = array_keys($schemas[$schema]['properties']);

			$answer = self::send('GET', "/api/objects/$entity");
			self::assertSame(200, $answer['status'], "/api/objects/$entity answered {$answer['status']}");
			$rows = json_decode($answer['body'], true, flags: JSON_THROW_ON_ERROR);
			self::assertNotSame([], $rows, "the fixture leaves $entity empty, so nothing here is measured off a response");

			$keys = array_keys($rows[0]);
			self::assertSame([], array_values(array_diff($keys, $documented)), "$entity answered keys $schema does not document");
			self::assertSame(
				[],
				array_values(array_diff($documented, $keys, ['userfields'])),
				"$schema documents properties a row of $entity does not carry"
			);

			// The single-object read, where userfields is attached and the schema is exact.
			$single = self::send('GET', "/api/objects/$entity/{$rows[0]['id']}");
			self::assertSame(200, $single['status'], "/api/objects/$entity/{$rows[0]['id']} answered {$single['status']}");
			$row = json_decode($single['body'], true, flags: JSON_THROW_ON_ERROR);

			if (in_array('userfields', $documented, true))
			{
				self::assertArrayHasKey('userfields', $row, "$schema documents userfields and the single read does not carry it");
			}

			self::assertSame(
				[],
				array_values(array_diff(array_keys($row), $documented, ['userfields'])),
				"$entity/{id} answered keys $schema does not document"
			);
		}
	}

	/**
	 * Every operation can fail in the schema-version gate before routing (503 text/plain),
	 * and an uncaught exception can become a production 500 ApiError. Error500 remains
	 * the development-only shape, including error_details.
	 */
	public function testServerErrorsUseProductionAndDevelopmentShapes(): void
	{
		$spec = self::spec();
		$checked = 0;
		foreach ($spec['paths'] as $path => $operations)
		{
			foreach ($operations as $method => $operation)
			{
				if (!in_array($method, ['get', 'post', 'put', 'patch', 'delete', 'head', 'options'], true))
				{
					continue;
				}
				$checked++;
				self::assertSame('#/components/responses/ServerError', $operation['responses']['500']['$ref'] ?? null, "$method $path must document production 500");
				self::assertSame('#/components/responses/SchemaUnavailable', $operation['responses']['503']['$ref'] ?? null, "$method $path must document the pre-routing 503");
			}
		}
		self::assertGreaterThan(170, $checked);
		self::assertSame('#/components/schemas/ApiError', $spec['components']['responses']['ServerError']['content']['application/json']['schema']['$ref']);
		self::assertSame('string', $spec['components']['responses']['SchemaUnavailable']['content']['text/plain']['schema']['type']);
		self::assertSame(['error_message'], $spec['components']['schemas']['ApiError']['required']);

		self::assertSame(
			['error_message', 'error_details'],
			array_keys($spec['components']['schemas']['Error500']['properties']),
			'Error500 must preserve the development-only details'
		);

		// The request helper runs in production mode, which is the half that is observable
		// from here: an error body carries error_message and nothing beside it, whichever
		// end of the handler produced it. The 500 itself is exercised where it can be - the
		// errors phase (.devtools/pgsql/error-path-tests.php) invokes ExceptionController
		// directly, because an uncaught fault cannot be provoked through the stack.
		foreach (['/api/objects/tasks/999999999', '/api/objects/not_an_entity'] as $path)
		{
			$failed = self::send('GET', $path);
			self::assertGreaterThanOrEqual(400, $failed['status'], $path);
			$body = json_decode($failed['body'], true, flags: JSON_THROW_ON_ERROR);
			self::assertArrayHasKey('error_message', $body, $path);
			self::assertArrayNotHasKey('error_details', $body, "$path carries error_details in production");
		}
	}

	/**
	 * `ApiKey` and `Session` described `api_keys` and `sessions`, and no route answers
	 * either. `api_keys` is an `ExposedEntity` but is the sole member of
	 * `ExposedEntityNoListing`, so `GenericEntityApiController` refuses both reads of it;
	 * `sessions` is not an `ExposedEntity` at all. Both answer 400, which is what the
	 * schemas were describing a response to.
	 *
	 * Deleted rather than routed, and here the deferral the journal pair got does not
	 * apply: these two relations hold credentials - a key's SHA-256 hash and hint, a live
	 * session key - and `ExposedEntityNoListing` exists to stop the generic route answering
	 * the first of them. Exposing them is not a gap plan 14 lists among the reads it says
	 * are "argued explicitly rather than slipped in"; it is something the design refuses.
	 * The document claiming otherwise was the only thing saying it might happen.
	 *
	 * CurrentUserCapabilities reports key_type, read_only and scoped for the calling
	 * credential. The /manageapikeys page renders the rows themselves.
	 */
	public function testTheCredentialSchemasStayDeleted(): void
	{
		$spec = self::spec();

		foreach (['ApiKey' => 'api_keys', 'Session' => 'sessions'] as $schema => $entity)
		{
			self::assertArrayNotHasKey(
				$schema,
				$spec['components']['schemas'],
				"$schema is declared again. If a route now answers $entity rows, that is a widening "
					. 'to argue rather than a schema to restore, and this test is where to record the argument.'
			);

			self::assertSame(400, self::send('GET', "/api/objects/$entity")['status'], $entity);
			self::assertSame(400, self::send('GET', "/api/objects/$entity/1")['status'], "$entity/1");
		}

		// The two reasons those 400s hold, so the day either changes this test is the one
		// that fails rather than the reachability walk above.
		self::assertSame(['api_keys'], $spec['components']['schemas']['ExposedEntityNoListing']['enum']);
		self::assertNotContains('sessions', $spec['components']['schemas']['ExposedEntity']['enum']);
		self::assertNotContains('api_key_permissions', $spec['components']['schemas']['ExposedEntity']['enum']);
		self::assertNotContains('api_key_permissions_resolved', $spec['components']['schemas']['ExposedEntity']['enum']);
	}

	// ----------------------------------------------------------------------- the document

	/** @return array<string,mixed> */
	private static function spec(): array
	{
		if (self::$spec === null)
		{
			self::$spec = json_decode(
				file_get_contents(VICTUAL_ROOT_PATH . '/victual.openapi.json'),
				true,
				flags: JSON_THROW_ON_ERROR
			);
		}

		return self::$spec;
	}
}
