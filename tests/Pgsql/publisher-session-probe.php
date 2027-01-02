<?php

// Run in a child so the configuration, clock and APCu stand-in affect only this probe.
namespace Victual\Services\Database
{
	function hrtime(bool $asNumber): int
	{
		return $GLOBALS['elapsed'];
	}
}

namespace
{
	use Victual\Services\Database\PublisherSession;
	use Victual\Services\Database\Schema\RoleNames;

	if (!function_exists('apcu_enabled'))
	{
		function apcu_enabled(): bool
		{
			return true;
		}

		function apcu_fetch(string $key): mixed
		{
			return $GLOBALS['cache'][$key] ?? false;
		}

		function apcu_store(string $key, mixed $value, int $ttl): bool
		{
			$GLOBALS['cache'][$key] = $value;
			return true;
		}
	}

	define('VICTUAL_DATAPATH', getenv('VICTUAL_DATAPATH'));
	require dirname(__DIR__, 2) . '/packages/autoload.php';
	require dirname(__DIR__, 2) . '/config-dist.php';

	$elapsed = 0;
	if (isset($argv[1]))
	{
		PublisherSession::CheckReadiness();
		exit(0);
	}

	$session = PublisherSession::FromConfiguration();
	PublisherSession::CheckReadiness();
	$roles = RoleNames::FromConfiguration();
	$publisher = $roles->Quoted('mqtt_publisher');
	$migrator = new PDO('pgsql:host=' . VICTUAL_DB_HOST . ';port=' . VICTUAL_DB_PORT . ';dbname=' . VICTUAL_DB_NAME,
		VICTUAL_DB_USER, VICTUAL_DB_PASSWORD);
	$migrator->exec("GRANT SELECT (price) ON public.stock TO $publisher");
	$work = fn () => $session->Transaction(fn () => $session->Rows("SELECT current_setting('victual.trace') AS trace, session_user AS login")[0]);
	$publish = function (bool $request) use ($session, $work, $roles): string
	{
		try
		{
			$row = $session->WithPublicationLock($work, $request);
			return $row === ['trace' => 'on', 'login' => $roles->Get('mqtt_publisher')] ? 'published' : 'wrong context';
		}
		catch (RuntimeException $error)
		{
			return 'refused';
		}
	};

	$elapsed = 59_000_000_000;
	$results = [$publish(true), $publish(false)];
	$elapsed = 60_000_000_000;
	PublisherSession::CheckReadiness();
	$results[] = $publish(true);
	$migrator->exec("REVOKE SELECT (price) ON public.stock FROM $publisher");
	$results[] = $publish(true);
	$results[] = $publish(false);
	$elapsed = 120_000_000_000;
	$results[] = $publish(true);
	echo implode(',', $results) . PHP_EOL;
}
