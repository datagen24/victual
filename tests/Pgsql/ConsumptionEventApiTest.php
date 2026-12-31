<?php

namespace Victual\Tests\Pgsql;

use PDO;
use Victual\Services\ApiKeyService;
use Victual\Services\StockService;
use Victual\Tests\Support\PgsqlSchemaTestCase;
use Victual\Tests\Support\Subprocess;

/**
 * The external consumption routes through the whole middleware stack, one process per request
 * (tests/Pgsql/request-subprocess-helper.php), so the acting user is the key's user: status codes and
 * error tokens on the wire, strict types in the body, per-user isolation, key rotation, stock attribution
 * and the generic surfaces staying closed (ADR-0041 rules 1, 10 and 11).
 */
class ConsumptionEventApiTest extends PgsqlSchemaTestCase
{
	private static PDO $db;
	/** @var array<string,string> plaintext keys */
	private static array $keys = [];
	/** @var array<string,int> */
	private static array $users = [];
	private static int $unit;
	private static int $location;
	private static int $sequence = 0;
	private static string $bodyTime;

	/**
	 * Creates the alice, bob, viewer and nobody users with their permissions, a second API key for
	 * alice, and the shared quantity unit and location; also fixes the one-hour-old timestamp used
	 * in event bodies.
	 */
	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();

		self::$db = self::Pdo();
		self::$bodyTime = gmdate('Y-m-d\TH:i:s\Z', time() - 3600);
		$accounts = ['alice' => ['STOCK_VIEW', 'STOCK_CONSUME', 'STOCK_EDIT'], 'alice2' => null, 'bob' => ['STOCK_VIEW', 'STOCK_CONSUME', 'STOCK_EDIT'], 'viewer' => ['STOCK_VIEW'], 'nobody' => [],
			'events' => ['CONSUMPTION_EVENTS_READ', 'CONSUMPTION_EVENTS_UPDATE', 'CONSUMPTION_PRESETS_READ'],
			'mappings' => ['CONSUMPTION_MAPPINGS_READ', 'CONSUMPTION_MAPPINGS_UPDATE', 'CONSUMPTION_PRESETS_READ'],
			'blind' => ['CONSUMPTION_MAPPINGS_DELETE', 'CONSUMPTION_EVENTS_UPDATE'],
			'cleanup' => ['CONSUMPTION_PRESETS_READ', 'CONSUMPTION_MAPPINGS_UPDATE', 'CONSUMPTION_MAPPINGS_DELETE',
				'CONSUMPTION_MAPPINGS_READ', 'CONSUMPTION_EVENTS_UPDATE', 'CONSUMPTION_EVENTS_READ']];
		$next = 9501;
		foreach ($accounts as $name => $grants)
		{
			if ($grants === null)
			{
				// A second key for alice: a rotated key must find the same events (ADR-0041 rule 1).
				self::$users[$name] = self::$users['alice'];
				self::$keys[$name] = self::key(self::$users['alice']);
				continue;
			}

			$id = $next++;
			self::$users[$name] = $id;
			self::$db->exec("INSERT INTO users (id, username, password) VALUES ($id, 'ev-$name', 'fixture')");
			foreach ($grants as $permission)
			{
				self::$db->prepare('INSERT INTO user_permissions (user_id, permission_id) SELECT ?, id FROM permission_hierarchy WHERE name = ?')->execute([$id, $permission]);
			}
			self::$keys[$name] = self::key($id);
		}

		self::$unit = (int)self::$db->query("INSERT INTO quantity_units (name) VALUES ('EV tablet') RETURNING id")->fetchColumn();
		self::$location = (int)self::$db->query("INSERT INTO locations (name) VALUES ('EV organizer') RETURNING id")->fetchColumn();
	}

	/** Inserts a read-write default API key for the user and returns the plaintext key. */
	private static function key(int $userId): string
	{
		$plaintext = bin2hex(random_bytes(25));
		self::$db->prepare("INSERT INTO api_keys (api_key, key_hint, user_id, expires, key_type, read_only) VALUES (?, ?, ?, now() + interval '30 days', ?, 0)")
			->execute([ApiKeyService::HashKey($plaintext), substr($plaintext, -4), $userId, ApiKeyService::API_KEY_TYPE_DEFAULT]);

		return $plaintext;
	}

	/**
	 * Inserts a product in the shared unit and location, purchases the given amount of it into
	 * stock, and returns its id.
	 */
	private static function product(float $onHand): int
	{
		$statement = self::$db->prepare('INSERT INTO products (name, location_id, qu_id_purchase, qu_id_stock, qu_id_consume, qu_id_price) VALUES (?, ?, ?, ?, ?, ?) RETURNING id');
		$statement->execute(['EV product ' . ++self::$sequence, self::$location, self::$unit, self::$unit, self::$unit, self::$unit]);
		$id = (int)$statement->fetchColumn();
		StockService::GetInstance()->AddProduct($id, $onHand, '2999-12-31', StockService::TRANSACTION_TYPE_PURCHASE, '2026-01-01', null, self::$location);

		return $id;
	}

	/** Returns the total amount currently in stock for the product, 0 when there is none. */
	private static function onHand(int $product): float
	{
		return (float)self::$db->query("SELECT COALESCE(sum(amount), 0) FROM stock WHERE product_id = $product")->fetchColumn();
	}

	/** @return array{status: int, body: mixed, headers: array} */
	private static function send(string $method, string $path, ?string $as, $body = null, ?string $rawBody = null, string $contentType = 'application/json'): array
	{
		$spec = ['method' => $method, 'path' => $path];
		if ($body !== null)
		{
			$spec['body'] = $body;
		}
		if ($rawBody !== null)
		{
			$spec['rawBody'] = $rawBody;
		}
		$spec['headers'] = ($as !== null ? ['VICTUAL-API-KEY' => self::$keys[$as]] : []) + ($rawBody !== null ? ['Content-Type' => $contentType] : []);

		$inherited = array_filter(array_merge($_SERVER, $_ENV), 'is_scalar');
		$env = array_merge($inherited, [
			'RBAC_TEST_SCHEMA' => self::Schema(), 'PHPUNIT_DB_NAME' => getenv('PHPUNIT_DB_NAME'), 'VICTUAL_DATAPATH' => getenv('VICTUAL_DATAPATH'),
			'PGHOST' => getenv('PGHOST'), 'PGPORT' => getenv('PGPORT'), 'PGUSER' => getenv('PGUSER'), 'PGPASSWORD' => getenv('PGPASSWORD'), 'VICTUAL_ROOT' => VICTUAL_ROOT_PATH,
		]);
		$finished = Subprocess::Completed(Subprocess::run([PHP_BINARY, __DIR__ . '/request-subprocess-helper.php', base64_encode(json_encode($spec))], $env));
		$output = $finished['stdout'];
		$errors = $finished['stderr'];

		$start = strrpos($output, '{"status"');
		$response = $start === false ? null : json_decode(substr($output, $start), true);
		self::assertIsArray($response, "the request helper printed no JSON. stdout: $output stderr: $errors");
		$decoded = json_decode((string)$response['body'], true);
		$response['body'] = is_array($decoded) ? $decoded : $response['body'];

		return $response;
	}

	/**
	 * Builds a mapping request body for the product (unit label 'tablet', fixed location, effective
	 * from 2026-01-01), with $override replacing any field.
	 */
	private static function mapping(int $product, array $override = []): array
	{
		return $override + ['product_id' => $product, 'unit_labels' => ['tablet'], 'location' => ['mode' => 'fixed', 'location_id' => self::$location], 'effective_from' => '2026-01-01T00:00:00Z'];
	}

	/**
	 * Builds a taken-event request body for the medication reference (one tablet at the fixed
	 * timestamp), with $extra overriding any field.
	 */
	private static function event(string $ref, array $extra = []): array
	{
		return $extra + ['status' => 'taken', 'medication_ref' => $ref, 'quantity' => 1, 'unit_label' => 'tablet', 'occurred_at' => self::$bodyTime];
	}

	public function testEventAndMappingGrantsAreIndependent(): void
	{
		$mapping = '/api/consumption/mappings/healthkit/narrow';
		$event = '/api/consumption/events/healthkit/narrow';
		$body = self::mapping(self::product(10));
		self::assertSame(201, self::send('PUT', $mapping, 'mappings', $body)['status']);
		self::assertSame(200, self::send('GET', $mapping, 'mappings')['status']);
		self::assertSame(403, self::send('DELETE', $mapping, 'mappings')['status']);
		self::assertSame(403, self::send('GET', $mapping, 'events')['status']);
		self::assertSame(403, self::send('PUT', $mapping, 'events', $body)['status']);
		self::assertSame(403, self::send('DELETE', $mapping, 'blind')['status']);

		self::assertSame(403, self::send('PUT', $event, 'blind', self::event('narrow'))['status']);
		self::assertSame(403, self::send('PUT', $event, 'mappings', self::event('narrow'))['status']);
		self::assertSame(201, self::send('PUT', $event, 'events', self::event('narrow'))['status']);
		self::assertSame(200, self::send('GET', $event, 'events')['status']);
		self::assertSame(403, self::send('GET', $event, 'mappings')['status']);
		self::assertSame(403, self::send('POST', "$event/resolve", 'events', ['action' => 'approve_unit'])['status']);
		self::assertSame(403, self::send('DELETE', $event, 'events')['status']);
	}

	public function testMappingDeletionCannotEraseEventsWithoutTheEventDeleteGrant(): void
	{
		$mapping = '/api/consumption/mappings/healthkit/cleanup';
		$event = '/api/consumption/events/healthkit/cleanup';
		$body = self::mapping(self::product(10));
		self::assertSame(201, self::send('PUT', $mapping, 'cleanup', $body)['status']);
		self::assertSame(204, self::send('DELETE', $mapping, 'cleanup')['status']);
		self::assertSame(201, self::send('PUT', $event, 'cleanup', self::event('cleanup'))['status']);
		self::assertSame(200, self::send('POST', "$event/resolve", 'cleanup', ['action' => 'dismiss'])['status']);
		self::assertSame(201, self::send('PUT', $mapping, 'cleanup', $body)['status']);
		self::assertSame(403, self::send('DELETE', $mapping, 'cleanup')['status']);
		self::assertSame(200, self::send('GET', $mapping, 'cleanup')['status']);
		self::assertSame('dismissed', self::send('GET', $event, 'cleanup')['body']['state']);
	}

	/**
	 * Every consumption route answers 401 without a key and 403 to a caller with no grants, the
	 * write routes also answer 403 to a STOCK_VIEW-only caller, and a viewer can still read their
	 * own list.
	 */
	public function testEveryRouteNeedsAuthenticationAndTheRightPermissions(): void
	{
		$routes = [['GET', '/api/consumption/capabilities', false], ['GET', '/api/consumption/events', false], ['GET', '/api/consumption/events/healthkit/x', false],
			['GET', '/api/consumption/mappings', false], ['GET', '/api/consumption/mappings/healthkit/x', false],
			['PUT', '/api/consumption/events/healthkit/x', true], ['DELETE', '/api/consumption/events/healthkit/x', true], ['POST', '/api/consumption/events/healthkit/x/resolve', true],
			['POST', '/api/consumption/events/batch', true], ['POST', '/api/consumption/events/resolve', true],
			['PUT', '/api/consumption/mappings/healthkit/x', true], ['DELETE', '/api/consumption/mappings/healthkit/x', true]];

		foreach ($routes as [$method, $path, $writes])
		{
			self::assertSame(401, self::send($method, $path, null, $writes && $method !== 'DELETE' ? [] : null)['status'], "$method $path unauthenticated");
			self::assertSame(403, self::send($method, $path, 'nobody', $writes && $method !== 'DELETE' ? [] : null)['status'], "$method $path with no grants");

			if ($writes)
			{
				self::assertSame(403, self::send($method, $path, 'viewer', $method === 'DELETE' ? null : [])['status'], "$method $path needs its write permission");
			}
		}

		self::assertSame(200, self::send('GET', '/api/consumption/events', 'viewer')['status'], 'a viewer reads their own list');
	}

	/**
	 * The capabilities route answers 200 with contract version 1 and exactly the list of features
	 * the server implements.
	 */
	public function testCapabilitiesAdvertiseOnlyWhatTheServerDoes(): void
	{
		$response = self::send('GET', '/api/consumption/capabilities', 'alice');

		self::assertSame(200, $response['status']);
		self::assertSame(1, $response['body']['contract_version']);
		self::assertSame(['events', 'mappings', 'batch', 'bulk_resolve', 'manual_consume', 'deletion_reasons', 'not_logged', 'default_quantity', 'unit_labels', 'replaces', 'refill', 'refill_notices'], $response['body']['features']);
	}

	/**
	 * A mapping PUT returns 201 and then 200 on update, an event PUT books once (201) and replays
	 * as 200, stock drops by one, and the ledger row is attributed to the caller without leaking
	 * user_id or id in the body.
	 */
	public function testMappingThenEventThroughTheRoutesBooksOnceAndAttributesTheCaller(): void
	{
		$product = self::product(10);
		$put = self::send('PUT', '/api/consumption/mappings/healthkit/api-med-1', 'alice', self::mapping($product));
		$again = self::send('PUT', '/api/consumption/mappings/healthkit/api-med-1', 'alice', self::mapping($product, ['default_quantity' => 2]));

		self::assertSame([201, 200], [$put['status'], $again['status']], json_encode($put['body']));
		self::assertSame(2, $again['body']['default_quantity']);

		$first = self::send('PUT', '/api/consumption/events/healthkit/api-ev-1', 'alice', self::event('api-med-1'));
		$replay = self::send('PUT', '/api/consumption/events/healthkit/api-ev-1', 'alice', self::event('api-med-1'));

		self::assertSame([201, 'booked'], [$first['status'], $first['body']['state']], json_encode($first['body']));
		self::assertSame([200, true], [$replay['status'], $replay['body']['replayed']]);
		self::assertSame(9.0, self::onHand($product));
		self::assertSame(self::$users['alice'], (int)self::$db->query('SELECT user_id FROM stock_log WHERE transaction_id = ' . self::$db->quote($first['body']['transaction_id']) . ' LIMIT 1')->fetchColumn(), 'the booking is attributed to the caller');
		self::assertNull(self::$db->query('SELECT recipe_id FROM stock_log WHERE transaction_id = ' . self::$db->quote($first['body']['transaction_id']) . ' LIMIT 1')->fetchColumn());
		self::assertArrayNotHasKey('user_id', $first['body']);
		self::assertArrayNotHasKey('id', $first['body']);
	}

	/**
	 * A second API key of the same user replays the same event instead of creating one, and the key
	 * that first received the event is recorded only as audit data.
	 */
	public function testARotatedKeyFindsTheSameEventAndTheKeyIsOnlyAudit(): void
	{
		$product = self::product(10);
		self::send('PUT', '/api/consumption/mappings/healthkit/api-med-2', 'alice', self::mapping($product));

		$first = self::send('PUT', '/api/consumption/events/healthkit/api-ev-2', 'alice', self::event('api-med-2'));
		$second = self::send('PUT', '/api/consumption/events/healthkit/api-ev-2', 'alice2', self::event('api-med-2'));

		self::assertSame(201, $first['status']);
		self::assertSame([200, true], [$second['status'], $second['body']['replayed']], 'another key of the same user is the same identity');
		self::assertSame($first['body']['transaction_id'], $second['body']['transaction_id']);
		self::assertSame(9.0, self::onHand($product));
		$audit = self::$db->query("SELECT k.key_hint FROM consumption_events e JOIN api_keys k ON k.id = e.api_key_id WHERE e.source_event_id = 'api-ev-2'")->fetchColumn();
		self::assertSame(substr(self::$keys['alice'], -4), $audit, 'the key that received the event is recorded');
	}

	/**
	 * Another user gets 404 not_found for the event and mapping routes and sees empty lists;
	 * submitting the same ids as that user creates a separate event that needs its own mapping.
	 */
	public function testAnotherUsersEventAndMappingAreNotFoundAndTheirOwnIdsAreIndependent(): void
	{
		$product = self::product(10);
		self::send('PUT', '/api/consumption/mappings/healthkit/api-med-3', 'alice', self::mapping($product));
		self::send('PUT', '/api/consumption/events/healthkit/api-ev-3', 'alice', self::event('api-med-3'));

		foreach ([['GET', '/api/consumption/events/healthkit/api-ev-3', null], ['DELETE', '/api/consumption/events/healthkit/api-ev-3', null],
			['POST', '/api/consumption/events/healthkit/api-ev-3/resolve', ['action' => 'dismiss']], ['GET', '/api/consumption/mappings/healthkit/api-med-3', null],
			['DELETE', '/api/consumption/mappings/healthkit/api-med-3', null]] as [$method, $path, $body])
		{
			$hidden = self::send($method, $path, 'bob', $body);
			self::assertSame(404, $hidden['status'], "$method $path");
			self::assertSame('not_found', $hidden['body']['error']);
		}

		self::assertSame([], self::send('GET', '/api/consumption/events', 'bob')['body']);
		self::assertSame([], self::send('GET', '/api/consumption/mappings', 'bob')['body']);

		$theirs = self::send('PUT', '/api/consumption/events/healthkit/api-ev-3', 'bob', self::event('api-med-3'));
		self::assertSame([201, 'needs_mapping'], [$theirs['status'], $theirs['body']['state']], 'the same ids for another user are a separate event, with a mapping of their own to approve');
		self::assertSame('booked', self::send('GET', '/api/consumption/events/healthkit/api-ev-3', 'alice')['body']['state']);
	}

	/**
	 * Each rejected request (conflicting version, future time, reserved or malformed ids, bad
	 * status, bad transition, bad action or reason, invalid mapping, missing event) answers its
	 * documented HTTP status and error token and leaves stock unchanged.
	 */
	public function testRefusalsCarryTheirStatusAndToken(): void
	{
		$product = self::product(10);
		self::send('PUT', '/api/consumption/mappings/healthkit/api-med-4', 'alice', self::mapping($product));
		self::send('PUT', '/api/consumption/events/healthkit/api-ev-4', 'alice', self::event('api-med-4', ['source_updated_at' => '2026-10-09T10:00:00Z']));

		$cases = [
			['same version', 'PUT', '/api/consumption/events/healthkit/api-ev-4', self::event('api-med-4', ['quantity' => 3, 'source_updated_at' => '2026-10-09T10:00:00Z']), 409, 'same_version_different_payload'],
			['future', 'PUT', '/api/consumption/events/healthkit/api-ev-5', self::event('api-med-4', ['occurred_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 3600)]), 422, 'future_occurred_at'],
			['manual reserved', 'PUT', '/api/consumption/events/manual/api-ev-6', self::event('api-med-4'), 400, 'invalid_request'],
			['bad id', 'PUT', '/api/consumption/events/healthkit/has%20space', self::event('api-med-4'), 400, 'invalid_request'],
			['bad status', 'PUT', '/api/consumption/events/healthkit/api-ev-7', ['status' => 'maybe'], 400, 'invalid_request'],
			['transition', 'POST', '/api/consumption/events/healthkit/api-ev-4/resolve', ['action' => 'void'], 409, 'invalid_transition'],
			['unknown action', 'POST', '/api/consumption/events/healthkit/api-ev-4/resolve', ['action' => 'erase'], 400, 'invalid_request'],
			['bad reason', 'DELETE', '/api/consumption/events/healthkit/api-ev-4?reason=bored', null, 400, 'invalid_request'],
			['mapping both targets', 'PUT', '/api/consumption/mappings/healthkit/api-med-5', self::mapping($product, ['recipe_id' => 1]), 400, 'invalid_request'],
			['mapping manual', 'PUT', '/api/consumption/mappings/manual/api-med-5', self::mapping($product), 400, 'invalid_request'],
			['mapping unknown product', 'PUT', '/api/consumption/mappings/healthkit/api-med-5', self::mapping(987654), 422, 'invalid_mapping'],
			['missing event', 'GET', '/api/consumption/events/healthkit/nope', null, 404, 'not_found'],
		];

		foreach ($cases as [$label, $method, $path, $body, $status, $token])
		{
			$response = self::send($method, $path, 'alice', $body);
			self::assertSame([$status, $token], [$response['status'], $response['body']['error'] ?? null], "$label: " . json_encode($response['body']));
		}

		self::assertSame(9.0, self::onHand($product), 'none of the refusals changed stock');
	}

	/**
	 * An event body with a string quantity, truncated JSON, a non-JSON content type or a JSON array
	 * is refused with 400 and books nothing.
	 */
	public function testTheBodyIsStrictJsonWithRealTypes(): void
	{
		$product = self::product(10);
		self::send('PUT', '/api/consumption/mappings/healthkit/api-med-6', 'alice', self::mapping($product));

		$stringQuantity = self::send('PUT', '/api/consumption/events/healthkit/api-ev-8', 'alice', self::event('api-med-6', ['quantity' => '1']));
		self::assertSame([400, 'invalid_request'], [$stringQuantity['status'], $stringQuantity['body']['error']], 'a quantity is a number, not a numeric string');

		$truncated = self::send('PUT', '/api/consumption/events/healthkit/api-ev-8', 'alice', null, '{"status": "taken"', 'application/json');
		self::assertSame(400, $truncated['status']);

		$wrongType = self::send('PUT', '/api/consumption/events/healthkit/api-ev-8', 'alice', null, 'status=taken', 'text/plain');
		self::assertSame(400, $wrongType['status']);

		$list = self::send('PUT', '/api/consumption/events/healthkit/api-ev-8', 'alice', null, '[1,2]', 'application/json');
		self::assertSame(400, $list['status'], 'a JSON array is not an event');
		self::assertSame(10.0, self::onHand($product));
	}

	/**
	 * A batch answers 200 with a per-item result (201 booked, 400 invalid_request), and a batch of
	 * zero or of 51 events is refused with 400.
	 */
	public function testBatchReportsEachItemAndABatchOfZeroOrOver50IsRefused(): void
	{
		$product = self::product(10);
		self::send('PUT', '/api/consumption/mappings/healthkit/api-med-7', 'alice', self::mapping($product));

		$batch = self::send('POST', '/api/consumption/events/batch', 'alice', ['events' => [
			['source_system' => 'healthkit', 'source_event_id' => 'api-b-1'] + self::event('api-med-7'),
			['source_system' => 'healthkit', 'source_event_id' => 'api-b-2', 'status' => 'dancing'],
		]]);

		self::assertSame(200, $batch['status']);
		self::assertSame([201, 400], array_column($batch['body'], 'http_status'));
		self::assertSame('booked', $batch['body'][0]['event']['state']);
		self::assertSame('invalid_request', $batch['body'][1]['error']['error']);
		self::assertSame(400, self::send('POST', '/api/consumption/events/batch', 'alice', ['events' => []])['status']);
		self::assertSame(400, self::send('POST', '/api/consumption/events/batch', 'alice', ['events' => array_fill(0, 51, ['source_system' => 'healthkit', 'source_event_id' => 'x'])])['status']);
	}

	/**
	 * The event list filters by comma-separated state and rejects an unknown state; deleting a
	 * mapping answers 204, then 404, and an event that already booked stock survives it.
	 */
	public function testTheListFiltersByStateAndMappingDeletionAnswers204(): void
	{
		$product = self::product(10);
		self::send('PUT', '/api/consumption/mappings/healthkit/api-med-8', 'alice', self::mapping($product));
		self::send('PUT', '/api/consumption/events/healthkit/api-l-1', 'alice', self::event('api-med-8'));
		self::send('PUT', '/api/consumption/events/healthkit/api-l-2', 'alice', self::event('api-med-unmapped'));

		$review = self::send('GET', '/api/consumption/events?state=needs_review,needs_mapping', 'alice');
		self::assertSame(['api-l-2'], array_column($review['body'], 'source_event_id'));
		self::assertSame(400, self::send('GET', '/api/consumption/events?state=imaginary', 'alice')['status']);

		self::assertSame(204, self::send('DELETE', '/api/consumption/mappings/healthkit/api-med-8', 'alice')['status']);
		self::assertSame(404, self::send('GET', '/api/consumption/mappings/healthkit/api-med-8', 'alice')['status']);
		self::assertSame('booked', self::send('GET', '/api/consumption/events/healthkit/api-l-1', 'alice')['body']['state'], 'an event that booked stock outlives its mapping');
	}

	/**
	 * The generic object and userfield routes answer 400 for the consumption mapping, event and
	 * event-line tables.
	 */
	public function testGenericRoutesRefuseTheMappingTableToo(): void
	{
		foreach (['consumption_mappings', 'consumption_events', 'consumption_event_lines'] as $table)
		{
			self::assertSame(400, self::send('GET', "/api/objects/$table", 'alice')['status'], $table);
			self::assertSame(400, self::send('GET', "/api/objects/$table/1", 'alice')['status'], $table);
			self::assertSame(400, self::send('GET', "/api/userfields/$table/1", 'alice')['status'], $table);
		}
	}

	/** Creates a two-product event, undoes the first booking and replays it to persist the partial undo. */
	private static function partiallyUndoneEvent(string $ref): array
	{
		$lines = [];
		$products = [self::product(3), self::product(3)];
		foreach ($products as $product)
		{
			$lines[] = ['product_id' => $product, 'amount' => 1, 'qu_id' => self::$unit];
		}
		$recipe = self::send('POST', '/api/consumption/recipes', 'alice', ['name' => $ref, 'lines' => $lines]);
		self::assertSame(200, $recipe['status']);
		$id = $recipe['body']['created_object_id'];
		$recipeEvents = "/api/consumption/recipes/$id/events";
		$mapping = self::send('PUT', "/api/consumption/mappings/healthkit/$ref", 'alice', [
			'recipe_id' => $id, 'unit_labels' => ['dose'], 'location' => ['mode' => 'fixed', 'location_id' => self::$location],
			'effective_from' => '2026-01-01T00:00:00Z',
		]);
		self::assertSame(201, $mapping['status']);
		$event = "/api/consumption/events/healthkit/$ref-1";
		$body = self::event($ref, ['unit_label' => 'dose']);
		$booked = self::send('PUT', $event, 'alice', $body);
		self::assertSame([201, 'booked'], [$booked['status'], $booked['body']['state']]);
		$bookings = array_column(self::send('GET', $recipeEvents, 'alice')['body'][0]['lines'], 'stock_log_id', 'product_id');
		self::assertCount(2, $bookings);

		self::assertSame(204, self::send('POST', "/api/stock/bookings/{$bookings[$products[0]]}/undo", 'alice')['status']);
		$partial = self::send('PUT', $event, 'alice', $body);
		self::assertSame([200, true, 'needs_review', 'partially_undone'],
			[$partial['status'], $partial['body']['replayed'], $partial['body']['state'], $partial['body']['reason']]);
		$stillPartial = self::send('GET', $recipeEvents, 'alice')['body'][0];
		self::assertSame(['needs_review', 'partially_undone'], [$stillPartial['state'], $stillPartial['reason']]);

		return [$event, $recipeEvents, $products, $bookings[$products[1]]];
	}

	/**
	 * A replay persists a partial journal undo. Reversing the remaining booking in the journal
	 * then changes the event state on both read routes before another replay.
	 */
	public function testEventAndRecipeReadsAfterTheLastPartiallyUndoneBookingIsReversed(): void
	{
		[$event, $recipeEvents, , $remainingBooking] = self::partiallyUndoneEvent('api-journal');
		self::assertSame(204, self::send('POST', "/api/stock/bookings/{$remainingBooking}/undo", 'alice')['status']);

		$direct = self::send('GET', $event, 'alice');
		self::assertSame([200, 'undone', null], [$direct['status'], $direct['body']['state'], $direct['body']['reason']]);
		$listed = self::send('GET', $recipeEvents, 'alice');
		self::assertSame([200, 'api-journal-1', 'undone', null],
			[$listed['status'], $listed['body'][0]['source_event_id'], $listed['body'][0]['state'], $listed['body'][0]['reason']]);
		$stored = self::$db->prepare('SELECT state, reason FROM consumption_events WHERE id = ?');
		$stored->execute([$listed['body'][0]['id']]);
		self::assertSame(['needs_review', 'partially_undone'], $stored->fetch(PDO::FETCH_NUM), 'Reading the event leaves its stored state untouched');
	}

	public function testRecipeHistoryAndEventReadAsBookedAfterTheUndoneProductIsDeleted(): void
	{
		[$event, $recipeEvents, $products] = self::partiallyUndoneEvent('api-product-deletion');
		$delete = self::$db->prepare('DELETE FROM products WHERE id = ?');

		$stored = self::$db->prepare('SELECT state, reason FROM consumption_events WHERE id = ?');
		// Removing the undone product leaves one live booking. Removing the other empties the ledger.
		foreach ($products as $index => $product)
		{
			$delete->execute([$product]);
			$direct = self::send('GET', $event, 'alice');
			$list = self::send('GET', $recipeEvents, 'alice');
			self::assertSame([200, 200], [$direct['status'], $list['status']]);
			self::assertSame(['booked', null], [$direct['body']['state'], $direct['body']['reason']]);
			$history = $list['body'][0];
			self::assertCount(1 - $index, $history['lines']);
			self::assertSame(['booked', null], [$history['state'], $history['reason']]);
			$stored->execute([$history['id']]);
			self::assertSame(['needs_review', 'partially_undone'], $stored->fetch(PDO::FETCH_NUM));

			// The recipe undo route still requires a stored booking.
			$undo = self::send('POST', "$recipeEvents/{$history['id']}/undo", 'alice');
			self::assertSame([409, 'invalid_state', 'Only a booked consumption can be undone'],
				[$undo['status'], $undo['body']['error'], $undo['body']['error_message']]);
		}
	}
}
