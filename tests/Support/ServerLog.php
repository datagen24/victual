<?php

namespace Victual\Tests\Support;

use PDO;

/**
 * What the PostgreSQL server writes to its own log. SUITE_SERVER_LOG is the shell command that prints
 * the log, for example "docker logs <container> 2>&1".
 */
final class ServerLog
{
	public static function IsReadable(): bool
	{
		return (string)getenv('SUITE_SERVER_LOG') !== '';
	}

	/**
	 * Runs $work and returns everything the server logged meanwhile, by whomever. The server writes a
	 * mark before and after it, so a log that is not the server's, or lacks a part, fails.
	 *
	 * @return array{0: mixed, 1: string} What $work returned, and the log
	 */
	public static function During(callable $work): array
	{
		$admin = SuiteConnection::AsAdmin();
		$start = self::Mark($admin);
		$result = $work();
		$end = self::Mark($admin);

		for ($attempt = 0; $attempt < 50; $attempt++)
		{
			$log = Subprocess::Completed(Subprocess::run(['bash', '-c', getenv('SUITE_SERVER_LOG')], getenv()))['stdout'];
			$from = strpos($log, $start);
			$to = strpos($log, $end);

			if ($from !== false && $to !== false)
			{
				return [$result, substr($log, $from, $to - $from)];
			}

			usleep(200_000);
		}

		throw new \RuntimeException('SUITE_SERVER_LOG does not print the log of the server under test');
	}

	private static function Mark(PDO $admin): string
	{
		$mark = 'server-log-mark-' . bin2hex(random_bytes(8));
		$admin->exec("DO \$\$ BEGIN RAISE LOG '$mark'; END \$\$");

		return $mark;
	}
}
