<?php

namespace Victual\Tests\Support;

use PDO;
use Victual\Services\Database\Schema\RoleNames;

/**
 * A throwaway database with ten roles of its own, made by deploy/postgres/roles.sql the way an
 * operator runs it, for a test that has to be the migrating role or the application's.
 *
 * Roles belong to the whole server, so each instance uses a random prefix: it never touches the
 * roles of a deployment or of another test, and the configurable names are exercised by every use.
 * The connection settings are constants fixed once per process, so anything run as a role runs in
 * a child process.
 */
class ProvisionedDatabase
{
	public readonly string $Name;
	public readonly RoleNames $Roles;
	private readonly string $Prefix;
	private readonly string $DataPath;
	private PDO $Admin;

	/** @var array<string, string> */
	private const PASSWORDS = ['migrate' => 'throwaway-migrate', 'app' => 'throwaway-app', 'mqtt_publisher' => 'throwaway-publisher'];

	/** @param self|null $template A database to copy, whose roles the copy keeps */
	public function __construct(private readonly ?self $Template = null)
	{
		$id = bin2hex(random_bytes(4));
		$this->Name = 'victual_provisioned_' . $id;
		$this->Prefix = $Template->Prefix ?? 'victual_t' . $id . '_';
		$this->Roles = $Template->Roles ?? new RoleNames($this->Prefix);
		$this->DataPath = sys_get_temp_dir() . '/' . $this->Name;
		mkdir($this->DataPath, 0700, true);

		$this->Admin = SuiteConnection::AsAdmin();
		$this->Admin->exec('CREATE DATABASE ' . $this->Name . ($Template === null ? '' : ' TEMPLATE ' . $Template->Name));

		// A copy has the objects' privileges and not the database's own.
		$this->Provision();
	}

	/** Runs roles.sql; safe to repeat. */
	public function Provision(bool $sampleTransactions = false): void
	{
		$finished = Subprocess::Completed(Subprocess::run(
			['psql', '--no-psqlrc', '--quiet', '-v', 'ON_ERROR_STOP=1', '-v', 'db=' . $this->Name, '-v', 'role_prefix=' . $this->Prefix, '-f', VICTUAL_ROOT_PATH . '/deploy/postgres/roles.sql'],
			['PGDATABASE' => $this->Name, 'PGUSER' => getenv('SUITE_ADMIN_USER'), 'PGPASSWORD' => getenv('SUITE_ADMIN_PASSWORD'),
				'MIGRATE_PASSWORD' => self::PASSWORDS['migrate'], 'APP_PASSWORD' => self::PASSWORDS['app'],
				'MQTT_PUBLISHER_PASSWORD' => self::PASSWORDS['mqtt_publisher']]
			+ ($sampleTransactions ? ['PGOPTIONS' => '-c log_transaction_sample_rate=1'] : []) + getenv()
		));

		if ($finished['exit'] !== 0)
		{
			throw new \RuntimeException("deploy/postgres/roles.sql failed:\n" . $finished['stdout'] . $finished['stderr']);
		}
	}

	/** Connected as the suite's superuser. */
	public function AsAdmin(): PDO
	{
		return SuiteConnection::AsAdmin($this->Name);
	}

	/** @param string $purpose "migrate", "app" or "mqtt_publisher" */
	public function AsRole(string $purpose): PDO
	{
		return self::Connection($this->Name, $this->Roles->Get($purpose), self::PASSWORDS[$purpose]);
	}

	/** Return the backend PID before executing a potentially blocking statement. */
	public function StartSql(string $purpose, string $sql): Subprocess
	{
		return Subprocess::start(
			['psql', '-XqAt', '-v', 'ON_ERROR_STOP=1', '-c', 'SELECT pg_backend_pid()', '-c', $sql],
			['PGDATABASE' => $this->Name, 'PGUSER' => $this->Roles->Get($purpose), 'PGPASSWORD' => self::PASSWORDS[$purpose]] + getenv()
		);
	}

	/**
	 * Runs a PHP script of a tree as one of the logins, configured through VICTUAL_* variables
	 * alone, as a serving container is.
	 *
	 * @param string[] $command The script and its arguments
	 * @param array<string, string> $settings Further VICTUAL_* variables
	 * @return array{0: int, 1: string} exit status, and stdout and stderr together
	 */
	public function Run(array $command, string $purpose = 'migrate', array $settings = []): array
	{
		$finished = Subprocess::Completed(Subprocess::run([PHP_BINARY, ...$command], $settings + [
			'VICTUAL_DB_DRIVER' => 'pgsql',
			'VICTUAL_DB_HOST' => (string)getenv('PGHOST'),
			'VICTUAL_DB_PORT' => (string)getenv('PGPORT'),
			'VICTUAL_DB_NAME' => $this->Name,
			'VICTUAL_DB_USER' => $this->Roles->Get($purpose),
			'VICTUAL_DB_PASSWORD' => self::PASSWORDS[$purpose],
			'VICTUAL_DB_ROLE_PREFIX' => $this->Prefix,
			'VICTUAL_DATAPATH' => $this->DataPath
		] + getenv()));

		return [$finished['exit'], $finished['stdout'] . $finished['stderr']];
	}

	/** @return array{0: int, 1: string} */
	public function Migrate(string ...$arguments): array
	{
		return $this->Run([VICTUAL_ROOT_PATH . '/bin/victual-migrate', ...$arguments]);
	}

	public function Drop(): void
	{
		$this->Admin->exec('DROP DATABASE IF EXISTS ' . $this->Name . ' WITH (FORCE)');
		@rmdir($this->DataPath);

		foreach ($this->Template === null ? $this->Roles->All() : [] as $role)
		{
			$this->Admin->exec('DROP ROLE IF EXISTS ' . RoleNames::Quote($role));
		}
	}

	private static function Connection(string $database, string $user, string $password): PDO
	{
		return new PDO('pgsql:host=' . getenv('PGHOST') . ';port=' . getenv('PGPORT') . ';dbname=' . $database, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
	}
}
