<?php

namespace Victual\Helpers;

/**
 * Whether the request being served is traced in the PostgreSQL server log, and what the host reports
 * about it at the end (ADR-0062 decisions 4, 5 and 7).
 *
 * Tracing adds lines to a log and nothing else. It never decides what a caller may do.
 */
class RequestTrace
{
	public const HEADER = 'X-Victual-Trace';

	/** An administrator asked for this request, which is also the only way to have plans captured */
	private static bool $Requested = false;

	/** @var bool[] Whether plans were captured, for each transaction that was asked for them */
	private static array $PlansCaptured = [];

	private static ?string $LogMinMessages = null;

	/** How many EnterCredentialWork() calls are open */
	private static int $CredentialWorkDepth = 0;

	public static function StartRequest(): void
	{
		self::$Requested = false;
		self::$PlansCaptured = [];
		self::$LogMinMessages = null;
		self::$CredentialWorkDepth = 0;
	}

	/** The caller sent the header and may use it. Means nothing while DB_TRACE is off. */
	public static function Request(): void
	{
		self::$Requested = self::Mode() !== 'off';
	}

	/** Whether a transaction that starts now is traced. In "all" mode that includes a command's. */
	public static function IsActive(): bool
	{
		return self::$CredentialWorkDepth === 0 && (self::$Requested || self::Mode() === 'all');
	}

	/** Nothing is traced until LeaveCredentialWork(); see DatabaseService::RunCredentialWork(). */
	public static function EnterCredentialWork(): void
	{
		self::$CredentialWorkDepth++;
	}

	public static function LeaveCredentialWork(): void
	{
		self::$CredentialWorkDepth--;
	}

	public static function WantsPlans(): bool
	{
		return self::$Requested;
	}

	/** Takes what the start of a traced transaction told about the server. */
	public static function TransactionStarted(string $logMinMessages, ?bool $plansCaptured): void
	{
		self::$LogMinMessages = $logMinMessages;

		if ($plansCaptured !== null)
		{
			self::$PlansCaptured[] = $plansCaptured;
		}
	}

	/** Whether plans were captured in at least one transaction */
	public static function CapturedPlans(): bool
	{
		return in_array(true, self::$PlansCaptured, true);
	}

	/** @return string[] What an operator has to know to find the lines, or to see why there are none */
	public static function Problems(): array
	{
		$problems = [];

		// LOG ranks between ERROR and FATAL for the server log
		if (in_array(self::$LogMinMessages, ['fatal', 'panic'], true))
		{
			$problems[] = 'The trace lines are not written, because log_min_messages is ' . self::$LogMinMessages . ' on the database server';
		}

		if (in_array(false, self::$PlansCaptured, true))
		{
			$problems[] = 'Plan capture was unavailable: auto_explain is not loaded, or not every parameter it needs is granted';
		}

		return $problems;
	}

	private static function Mode(): string
	{
		return defined('VICTUAL_DB_TRACE') ? VICTUAL_DB_TRACE : 'off';
	}
}
