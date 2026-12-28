<?php
// ADR-0062 request-timing spike, loaded with -d auto_prepend_file. Not application code.
// prologue.patch makes DatabaseService::InTransaction() call SpikePrologue::Run() right
// after BEGIN. With VICTUAL_SPIKE_PROLOGUE=1 it sends decision 2's untraced prologue; on
// both instances it counts the transactions and, at shutdown, appends
// "<method> <path> <transactions> <prologues sent>" to VICTUAL_SPIKE_TXLOG.
final class SpikePrologue
{
	private static ?string $RequestId = null;
	private static int $Transactions = 0;
	private static int $Prologues = 0;
	private static bool $Registered = false;

	public static function Run(\PDO $pdo): void
	{
		self::$Transactions++;
		if (!self::$Registered)
		{
			self::$Registered = true;
			register_shutdown_function([self::class, 'Report']);
		}
		if (getenv('VICTUAL_SPIKE_PROLOGUE') !== '1')
		{
			return;
		}
		self::$RequestId ??= bin2hex(random_bytes(16));
		$statement = $pdo->prepare("SELECT set_config('victual.request_id', ?, true), set_config('application_name', ?, true)");
		$statement->execute([self::$RequestId, 'victual/' . self::$RequestId]);
		self::$Prologues++;
	}

	public static function Report(): void
	{
		$log = getenv('VICTUAL_SPIKE_TXLOG');
		if ($log)
		{
			$path = strtok($_SERVER['REQUEST_URI'] ?? '-', '?');
			file_put_contents($log, ($_SERVER['REQUEST_METHOD'] ?? 'CLI') . " $path " . self::$Transactions . ' ' . self::$Prologues . "\n", FILE_APPEND | LOCK_EX);
		}
	}
}
