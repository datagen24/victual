<?php

namespace Victual\Tests\Pgsql;

use PDO;
use Victual\Services\ApiKeyService;
use Victual\Services\Database\PostgresDialect;
use Victual\Tests\Support\PgBouncer;
use Victual\Tests\Support\PgsqlSchemaTestCase;
use Victual\Tests\Support\SuiteConnection;

class MqttPublisherPgBouncerTest extends PgsqlSchemaTestCase
{
	private const PRODUCTS = [41001, 41002];
	private static string $apiKey;
	private ?PgBouncer $pool = null;
	private array $processes = [];
	private string $directory;

	public static function setUpBeforeClass(): void
	{
		PgBouncer::RequireOrSkip();
		parent::setUpBeforeClass();
		$db = self::Pdo();
		$db->exec("INSERT INTO users(id, username, password) VALUES (41001, 'pool-publisher', 'fixture')");
		$db->exec("INSERT INTO user_permissions (user_id, permission_id)
			SELECT 41001, id FROM permission_hierarchy WHERE name = 'ADMIN'");
		self::$apiKey = bin2hex(random_bytes(25));
		$db->prepare("INSERT INTO api_keys (api_key, key_hint, user_id, expires, key_type)
			VALUES (?, ?, 41001, now() + interval '1 day', ?)")
			->execute([ApiKeyService::HashKey(self::$apiKey), substr(self::$apiKey, -4), ApiKeyService::API_KEY_TYPE_DEFAULT]);
		foreach (self::PRODUCTS as $id)
		{
			$db->prepare('INSERT INTO products (id, name, location_id, qu_id_purchase, qu_id_stock)
				VALUES (?, ?, 2, 2, 2)')->execute([$id, "Pool product $id"]);
		}
	}

	protected function setUp(): void
	{
		parent::setUp();
		$this->directory = VICTUAL_DATAPATH . '/mqtt-pool-' . bin2hex(random_bytes(6));
		mkdir($this->directory, 0700);
		$this->pool = new PgBouncer(1);
		$fixture = self::MigratorPdo();
		$fixture->exec("DELETE FROM mqtt_published_entities WHERE object_id = 'product_41001'");
		$fixture->exec('DELETE FROM mqtt_product_entities WHERE product_id = 41001');
		$fixture->exec('DELETE FROM shopping_list WHERE product_id IN (41001, 41002)');
	}

	protected function tearDown(): void
	{
		foreach (array_reverse($this->processes) as $process)
		{
			proc_terminate($process, 9);
			proc_close($process);
		}
		$this->pool?->Stop();
		foreach (glob($this->directory . '/*') as $file)
		{
			unlink($file);
		}
		rmdir($this->directory);
		parent::tearDown();
	}

	/** The request setting points to PgBouncer. The publisher setting points to PostgreSQL. */
	private function startWorker(int $brokerPort, bool $withPassword = true): int
	{
		$environment = array_intersect_key(getenv(), array_flip([
			'PATH', 'PHP_INI_SCAN_DIR', 'VICTUAL_COVERAGE_DIR', 'VICTUAL_COVERAGE_LABEL',
			'PGUSER', 'PGPASSWORD', 'PHPUNIT_DB_NAME', 'VICTUAL_DATAPATH', 'VICTUAL_DB_ROLE_PREFIX',
		]));
		$environment += [
			'PGHOST' => '127.0.0.1', 'PGPORT' => (string)$this->pool->Port,
			'VICTUAL_DB_HOST' => '127.0.0.1', 'VICTUAL_DB_PORT' => (string)$this->pool->Port,
			'VICTUAL_MQTT_ENABLED' => 'true', 'VICTUAL_MQTT_HOST' => '127.0.0.1',
			'VICTUAL_MQTT_PORT' => (string)$brokerPort, 'VICTUAL_MQTT_DB_HOST' => getenv('PGHOST'),
			'VICTUAL_MQTT_DB_PORT' => getenv('PGPORT'),
			'VICTUAL_MQTT_DB_PASSWORD' => $withPassword ? getenv('SUITE_ADMIN_PASSWORD') : '',
			'MQTT_TEST_TIMINGS' => $this->directory . '/timings',
		];
		$port = self::freePort();
		$this->startListener([PHP_BINARY, '-d', 'apc.enable_cli=1', '-d', 'error_log=' . $this->directory . '/php.log',
			'-S', '127.0.0.1:' . $port, '-t', VICTUAL_ROOT_PATH . '/public',
			__DIR__ . '/mqtt-publisher-timing-router.php'], $port, $environment);
		return $port;
	}

	private function startBroker(): int
	{
		$port = self::freePort();
		$this->startListener([PHP_BINARY, VICTUAL_ROOT_PATH . '/.devtools/mqtt/broker-standin.php', (string)$port,
			$this->directory . '/topics', $this->directory . '/messages'], $port, ['PATH' => getenv('PATH')]);
		return $port;
	}

	private static function freePort(): int
	{
		$socket = stream_socket_server('tcp://127.0.0.1:0');
		$port = (int)substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
		fclose($socket);
		return $port;
	}

	private function startListener(array $command, int $port, array $environment): void
	{
		// A longer timing run can fill a pipe with php -S access logs.
		$output = ['file', $this->directory . '/listeners.log', 'a'];
		$process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => $output, 2 => $output],
			$pipes, VICTUAL_ROOT_PATH, $environment);
		self::assertIsResource($process);
		$this->processes[] = $process;
		$this->waitUntil(function () use ($port)
		{
			$probe = @stream_socket_client("tcp://127.0.0.1:$port", $errno, $error, 0.1);
			if (!$probe)
			{
				return false;
			}
			fclose($probe);
			return true;
		}, "listener on port $port");
	}

	/** Send both HTTP requests before reading their responses. */
	private function request(int $port, ?int $productId = null)
	{
		$socket = stream_socket_client("tcp://127.0.0.1:$port", $errno, $error, 2);
		stream_set_timeout($socket, 10);
		if ($productId === null)
		{
			fwrite($socket, "GET /login HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n");
			return $socket;
		}
		$body = json_encode(['product_id' => $productId, 'product_amount' => 1], JSON_THROW_ON_ERROR);
		fwrite($socket, "POST /api/stock/shoppinglist/add-product HTTP/1.1\r\nHost: localhost\r\n"
			. "Connection: close\r\nContent-Type: application/json\r\nVICTUAL-API-KEY: " . self::$apiKey
			. "\r\nContent-Length: " . strlen($body) . "\r\n\r\n" . $body);
		return $socket;
	}

	private function response($socket, int $status): void
	{
		$response = stream_get_contents($socket);
		$timedOut = stream_get_meta_data($socket)['timed_out'];
		fclose($socket);
		self::assertFalse($timedOut, 'HTTP response timed out');
		self::assertMatchesRegularExpression("/^HTTP\/1\.[01] $status /", $response, $this->log());
	}

	private function log(): string
	{
		return (string)@file_get_contents($this->directory . '/php.log')
			. substr((string)@file_get_contents($this->directory . '/listeners.log'), -2000);
	}

	private function waitUntil(callable $observe, string $description): mixed
	{
		$deadline = microtime(true) + 10;
		do
		{
			if ($result = $observe())
			{
				return $result;
			}
			usleep(10000);
		} while (microtime(true) < $deadline);
		self::fail("Timed out waiting for $description. " . $this->log());
	}

	private static function publicationLocks(PDO $observer): array
	{
		$key = PostgresDialect::PUBLICATION_ADVISORY_LOCK_KEY;
		return $observer->query("SELECT pid, usename, granted
			FROM pg_locks JOIN pg_stat_activity USING (pid)
			WHERE datname = current_database() AND locktype = 'advisory'
				AND classid = 0 AND objid = $key AND objsubid = 1
			ORDER BY granted DESC")->fetchAll(PDO::FETCH_ASSOC);
	}

	private function shoppingMessages(): array
	{
		$messages = [];
		foreach (@file($this->directory . '/messages', FILE_IGNORE_NEW_LINES) ?: [] as $line)
		{
			$packet = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
			if ($packet['topic'] === 'victual/state/shopping_list')
			{
				self::assertTrue($packet['retain']);
				$messages[] = json_decode($packet['payload'], true, flags: JSON_THROW_ON_ERROR);
			}
		}
		return $messages;
	}

	public function testTwoPooledWritesPublishOnSeparateDirectSessions(): void
	{
		$observer = SuiteConnection::AsAdmin();
		$blocker = self::MigratorPdo();
		$broker = $this->startBroker();
		$first = $this->startWorker($broker);
		$second = $this->startWorker($broker);
		$pooled = $this->pool->Connect(getenv('PHPUNIT_DB_NAME'));
		$request = $pooled->query('SELECT pg_backend_pid() AS pid, session_user AS login')->fetch(PDO::FETCH_ASSOC);
		self::assertSame(getenv('PGUSER'), $request['login']);
		unset($pooled);
		self::Pdo()->exec('INSERT INTO mqtt_product_entities (product_id) VALUES (41001)');
		// Pause the first publisher's ledger insert after its broker send. The second
		// caller can commit, but its publisher must wait for the first one's session.
		$blocker->beginTransaction();
		try
		{
			$blocker->exec('LOCK TABLE public.mqtt_published_entities IN SHARE MODE');
			$one = $this->request($first, self::PRODUCTS[0]);
			$holder = $this->waitUntil(fn () => self::publicationLocks($observer)[0] ?? null, 'first publication lock');
			self::assertTrue($holder['granted']);
			self::assertSame(getenv('SUITE_PUBLISHER_USER'), $holder['usename']);
			// Wait for the ledger write so the first snapshot predates the second request.
			$blockedAtLedger = $observer->prepare("SELECT EXISTS(SELECT FROM pg_locks
				WHERE pid = ? AND relation = 'public.mqtt_published_entities'::regclass
					AND mode = 'RowExclusiveLock' AND NOT granted)");
			$this->waitUntil(static function () use ($blockedAtLedger, $holder)
			{
				$blockedAtLedger->execute([$holder['pid']]);
				return $blockedAtLedger->fetchColumn();
			}, 'the publisher recording its send');
			$two = $this->request($second, self::PRODUCTS[1]);
			$locks = $this->waitUntil(static function () use ($observer)
			{
				$locks = self::publicationLocks($observer);
				return count($locks) === 2 ? $locks : false;
			}, 'second publication lock');
			self::assertSame($holder, $locks[0]);
			self::assertFalse($locks[1]['granted']);
			self::assertSame(getenv('SUITE_PUBLISHER_USER'), $locks[1]['usename']);
			self::assertNotEquals($holder['pid'], $locks[1]['pid']);
			self::assertSame(2, (int)self::Pdo()->query('SELECT count(*) FROM shopping_list
				WHERE product_id IN (41001, 41002) AND amount = 1')->fetchColumn());

			// Subtract the test class's own direct fixture connection.
			$released = $observer->prepare('SELECT xact_start IS NULL FROM pg_stat_activity WHERE pid = ?');
			$released->execute([$request['pid']]);
			self::assertTrue($released->fetchColumn());
			self::assertNotContains($request['pid'], array_column($locks, 'pid'));
			$peaks = $observer->prepare('SELECT usename, count(*) FROM pg_stat_activity
				WHERE datname = current_database() AND usename IN (?, ?) AND pid <> ? GROUP BY usename');
			$peaks->execute([getenv('PGUSER'), getenv('SUITE_PUBLISHER_USER'), self::Pdo()->query('SELECT pg_backend_pid()')->fetchColumn()]);
			$counts = $peaks->fetchAll(PDO::FETCH_KEY_PAIR);
			self::assertSame(1, (int)$counts[getenv('PGUSER')]);
			self::assertSame(2, (int)$counts[getenv('SUITE_PUBLISHER_USER')]);
			fwrite(STDOUT, "\nMQTT concurrent writes: 1 pooled request backend, 2 direct publisher backends\n");
		}
		finally
		{
			$blocker->rollBack();
		}

		$this->response($one, 204);
		$this->response($two, 204);
		$this->waitUntil(fn () => count($this->shoppingMessages()) === 2, 'both MQTT shopping snapshots');
		[$before, $after] = $this->shoppingMessages();
		self::assertSame([self::PRODUCTS[0]], array_column($before['attributes']['items'], 'product_id'));
		self::assertSame(self::PRODUCTS, array_column($after['attributes']['items'], 'product_id'));
		self::assertSame(1, (int)self::Pdo()->query("SELECT count(*) FROM mqtt_published_entities
			WHERE object_id = 'product_41001'")->fetchColumn());
		self::assertSame([], self::publicationLocks($observer));
	}

	public function testMissingPublisherPasswordKeepsLoginReady(): void
	{
		$broker = $this->startBroker();
		$worker = $this->startWorker($broker, false);
		$this->response($this->request($worker), 200);
		$this->waitUntil(fn () => str_contains($this->log(), 'Victual MQTT publisher readiness failed:'), 'the readiness diagnostic');
		$this->response($this->request($worker, self::PRODUCTS[0]), 204);
		self::assertSame(1, (int)self::Pdo()->query('SELECT amount FROM shopping_list WHERE product_id = 41001')->fetchColumn());
		self::assertFileDoesNotExist($this->directory . '/messages');
	}

	public function testRequestEndTimeForConcurrentShoppingWrites(): void
	{
		$broker = $this->startBroker();
		$first = $this->startWorker($broker);
		$second = $this->startWorker($broker);
		$pairs = max(1, min(100, (int)getenv('MQTT_TEST_SAMPLE_PAIRS')));
		// Warm both workers before measuring identical pairs of writes on base and head.
		for ($i = 0; $i <= $pairs; $i++)
		{
			$one = $this->request($first, self::PRODUCTS[0]);
			$two = $this->request($second, self::PRODUCTS[1]);
			$this->response($one, 204);
			$this->response($two, 204);
		}
		$this->waitUntil(fn () => count($this->shoppingMessages()) === 2 * ($pairs + 1), 'every unblocked publish');
		$timings = array_slice(file($this->directory . '/timings', FILE_IGNORE_NEW_LINES), 2);
		self::assertCount(2 * $pairs, $timings);
		$records = array_map(static fn (string $row) => explode(' ', $row), $timings);
		$cache = array_unique(array_column($records, 1));
		self::assertCount(1, $cache);
		$samples = array_map('intval', array_column($records, 0));
		sort($samples, SORT_NUMERIC);
		$count = count($samples);
		$median = ($samples[$pairs - 1] + $samples[$pairs]) / 2e6;
		$p95 = $samples[(int)ceil(0.95 * $count) - 1] / 1e6;
		printf("\nMQTT worker shutdown: %d requests at concurrency 2, APCu %s, median %.3f ms, p95 %.3f ms\n",
			$count, $cache[0], $median, $p95);
	}
}
