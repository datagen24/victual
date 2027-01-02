<?php

namespace Victual\Services;

use Victual\Helpers\RequestTrace;
use Victual\Services\Database\ChangeTrackingLessQlDatabase;
use Victual\Services\Database\DatabaseDialect;
use Victual\Services\Database\PrincipalReference;
use Victual\Services\Database\PublisherSession;
use Victual\Services\Influx\BookingEventPublisher;
use Victual\Services\Influx\InfluxEventWriter;
use Victual\Services\Mqtt\MqttStatePublicationService;
use LessQL\Database;

/**
 * Central access point to the database: owns the single PDO connection, the LessQL
 * wrapper around it, and the DatabaseDialect for the configured engine.
 *
 * The dialect (SQLite or PostgreSQL, chosen via DB_DRIVER) encapsulates everything
 * engine specific - connection setup, identifier quoting and the "db changed time"
 * bookkeeping. This service routes both LessQL writes and raw SQL through the dialect
 * so that change tracking stays accurate on engines that need it (PostgreSQL); on
 * SQLite the file modification time covers it for free.
 */
class DatabaseService
{
	private static $DbConnection = null;
	private static $DbConnectionRaw = null;
	private static $Dialect = null;
	private static $instance = null;
	private static $ShutdownHandlerRegistered = false;
	private bool $CheckPublisher = false;
	private static $DataChanged = false;

	/**
	 * The user this request acts for, as SetCurrentUserId() was told, or null. Held here
	 * rather than on the database session (issue #1183): it reaches the database only as a
	 * transaction-local setting, inside the transaction of a statement that reads it. Per
	 * request like every static here: PHP starts each request with a fresh copy.
	 *
	 * @var int|null
	 */
	private static $ActingUserId = null;

	/** The credential every transaction of this request acts through, or null; see SetPrincipal(). */
	private static ?PrincipalReference $Principal = null;

	/**
	 * How many RunAsBookkeeping() calls are currently on the stack. Above zero, writes
	 * reaching the database are not counted as data changes at all.
	 *
	 * A depth rather than a bool because the calls nest: a publish runs the ledger's
	 * bookkeeping inside its own, and an inner call finishing must not re-arm change
	 * tracking for the outer one that is still running.
	 *
	 * @var int
	 */
	private static $BookkeepingDepth = 0;

	/** How many RunAsAuthenticationUpkeep() calls are on the stack */
	private static int $AuthenticationUpkeepDepth = 0;

	/**
	 * Work to run inside the outermost transaction just before it commits, keyed so that a
	 * caller reached many times in one transaction registers once. See
	 * RegisterBeforeOutermostCommit().
	 *
	 * @var array<string, callable>
	 */
	private static $BeforeOutermostCommitListeners = [];

	/**
	 * Executes a SQL query once and returns its result set.
	 *
	 * Logging, the acting user's context and change tracking are the same as for
	 * ExecuteDbStatement(), so a statement that writes and returns rows (INSERT ...
	 * RETURNING) can be run through here too. $sql has to be a single statement.
	 *
	 * Pass $params for anything that would otherwise be interpolated into $sql -
	 * notably date cut-offs, which have to be computed in PHP because the engines
	 * disagree about date arithmetic (SQLite's DATE(x, '-6 months') has no
	 * PostgreSQL equivalent).
	 *
	 * @param array|null $params Positional placeholder values, or null for a plain query
	 * @return \PDOStatement|false The result statement, or false when execution failed
	 */
	public function ExecuteDbQuery(string $sql, ?array $params = null)
	{
		$pdo = $this->GetDbConnectionRaw();

		$this->LogQuery($sql, $params ?? []);

		$execute = fn () => $this->WithActingUserContext($sql, function () use ($pdo, $sql, $params)
		{
			if (empty($params))
			{
				return $pdo->query($sql);
			}

			$cmd = $pdo->prepare($sql);
			if ($cmd->execute($params) === false)
			{
				return false;
			}

			return $cmd;
		});
		$result = $this->GetDialect()->IsWriteStatement($sql) ? $this->RunWrite($execute) : $execute();

		if ($result !== false)
		{
			$this->TrackRawWrite($sql);
		}

		return $result;
	}

	/**
	 * Executes a SQL statement without returning a result set, throwing on failure.
	 *
	 * Without $params the statement is run via PDO::exec(), which (engine permitting)
	 * may contain several semicolon separated statements; with $params it is prepared
	 * and executed with the given positional values.
	 *
	 * @param array|null $params Positional placeholder values, or null for a plain exec
	 * @return bool Always true (an exception is thrown on failure)
	 */
	public function ExecuteDbStatement(string $sql, ?array $params = null)
	{
		$pdo = $this->GetDbConnectionRaw();

		$this->LogQuery($sql, $params ?? []);

		$execute = fn () => $this->WithActingUserContext($sql, function () use ($pdo, $sql, $params)
		{
			if ($params == null)
			{

				if ($pdo->exec($sql) === false)
				{
					throw new \Exception($pdo->errorInfo());
				}
			}
			else
			{
				$cmd = $pdo->prepare($sql);
				if ($cmd->execute($params) === false)
				{
					throw new \Exception($pdo->errorInfo());
				}
			}
		});

		$this->GetDialect()->IsWriteStatement($sql) ? $this->RunWrite($execute) : $execute();
		$this->TrackRawWrite($sql);

		return true;
	}

	/**
	 * Records that $sql, which has just succeeded, changed data - if it is a write and not
	 * bookkeeping. Raw SQL bypasses LessQL, whose query callback does this for its own writes.
	 */
	private function TrackRawWrite(string $sql): void
	{
		$dialect = $this->GetDialect();
		if ($dialect->IsWriteStatement($sql) && !$this->IsBookkeeping())
		{
			if ($dialect->RequiresChangeTracking())
			{
				$dialect->MarkDbChanged($this->GetDbConnectionRaw());
			}

			$this->MarkDataChanged();
		}
	}

	/**
	 * When the data last changed, as "Y-m-d H:i:s" (see DatabaseDialect::GetDbChangedTime()
	 * for the semantics external API clients rely on).
	 *
	 * @return string
	 */
	public function GetDbChangedTime()
	{
		return $this->GetDialect()->GetDbChangedTime($this->GetDbConnectionRaw());
	}

	/**
	 * The dialect for the configured database engine (created on first use from
	 * the DB_DRIVER setting, defaulting to SQLite).
	 */
	public function GetDialect(): DatabaseDialect
	{
		if (self::$Dialect == null)
		{
			self::$Dialect = DatabaseDialect::Create();
		}

		return self::$Dialect;
	}

	/**
	 * The shared LessQL wrapper around the PDO connection, configured for the current
	 * dialect (identifier delimiter, and a query callback for change tracking and
	 * query logging where needed).
	 *
	 * @return Database
	 */
	public function GetDbConnection()
	{
		if (self::$DbConnection == null)
		{
			$pdo = $this->GetDbConnectionRaw();
			$connection = new ChangeTrackingLessQlDatabase($pdo);
			self::$DbConnection = $connection;
			$connection->setPrimary('group_members', ['group_id', 'user_id']);
			$connection->setPrimary('group_roles', ['group_id', 'role_id']);
			$connection->setPrimary('user_roles', ['user_id', 'role_id']);
			$connection->setPrimary('user_roles_resolved', ['user_id', 'role_id']);
			$connection->setPrimary('role_permissions', ['role_id', 'permission_id']);
			$connection->setPrimary('label_printer_status', 'printer_id');

			$dialect = $this->GetDialect();
			$connection->setIdentifierDelimiter($dialect->GetIdentifierDelimiter());
			$connection->SetStatementGuard(fn(string $sql, callable $run) => $this->WithActingUserContext($sql, $run));
			$connection->SetWriteGuard(fn(callable $run) => $this->RunWrite($run));

			$trackChanges = $dialect->RequiresChangeTracking();

			// The after-commit publishes need the same "did this request write anything"
			// answer the changed time gives, and they need it on SQLite too - where the file
			// modification time makes per-statement tracking unnecessary and the callback
			// would otherwise not be installed at all. Both are asked, not just MQTT: they
			// are independently configurable, and gating the flag on one of them would make
			// the other silently do nothing on SQLite.
			$notifyOnChange = MqttStatePublicationService::IsEnabled() || InfluxEventWriter::IsEnabled();

			if ($trackChanges || $notifyOnChange || $this->IsQueryLoggingEnabled())
			{
				$connection->setQueryCallback(function ($query, $params) use ($pdo, $dialect, $trackChanges, $notifyOnChange, $connection)
				{
					$this->LogQuery($query, $params);

					if (($trackChanges || $notifyOnChange) && $dialect->IsWriteStatement($query)
						&& !$this->IsBookkeeping())
					{
						// Deferred until the statement this callback describes actually
						// succeeds (issue #534 follow-up): LessQL calls this callback
						// (onQuery()) before it prepares/executes the query, so a refused
						// write - e.g. deleting a product product_location_min_stock still
						// references - would otherwise already be marked as a change by the
						// time the resulting PDOException reaches the caller. See
						// ChangeTrackingLessQlDatabase's own docblock.
						$connection->SetOnWriteSucceeded(function () use ($dialect, $pdo, $trackChanges)
						{
							if ($trackChanges)
							{
								$dialect->MarkDbChanged($pdo);
							}

							$this->MarkDataChanged();
						});
					}
				});
			}
		}

		return self::$DbConnection;
	}

	/**
	 * The shared raw PDO connection, created and initialized by the dialect on first use.
	 *
	 * @return \PDO
	 */
	public function GetDbConnectionRaw()
	{
		if (self::$DbConnectionRaw == null)
		{
			$dialect = $this->GetDialect();

			$pdo = $dialect->CreateConnection();
			$dialect->OnConnected($pdo);

			self::$DbConnectionRaw = $pdo;
			$this->RegisterShutdownHandler();
		}

		return self::$DbConnectionRaw;
	}

	/**
	 * Runs $work inside a database transaction, committing on return and rolling back if
	 * it throws.
	 *
	 * Nesting is the reason this exists. PDO has no nested transactions, and the call
	 * graph already nests: RecipesService::ConsumeRecipe wraps and then calls
	 * ConsumeProduct and AddProduct; StockService::InventoryProduct delegates to one of
	 * those two; UndoTransaction loops over UndoBooking, which recurses into itself for
	 * correlated bookings. A naive beginTransaction() in each of those would throw the
	 * moment two of them met.
	 *
	 * So an inner call is a no-op: whoever opened the transaction owns committing it, and
	 * the innermost work simply joins it. That is the right semantics as well as the
	 * simple one — nothing here wants partial rollback, and an undo that half-succeeds is
	 * exactly the state these transactions exist to prevent. Savepoints would allow it and
	 * are supported by both engines, but no caller wants it; if one ever does, this
	 * signature does not have to change.
	 *
	 * "Is a transaction already open?" is asked of PDO rather than tracked in a counter of
	 * our own. A counter would only know about transactions opened through this method,
	 * and DatabaseMigrationService opens its own directly — so a migration that called a
	 * service would nest wrongly and the mistake would surface as a runtime error far from
	 * its cause.
	 *
	 * The engine-specific counterpart is on the dialect: engine-neutral composition
	 * belongs here; anything an engine does differently belongs there.
	 *
	 * **A rolled-back outermost call restores the change-tracking flags to what they were
	 * just before it began** (issue #534). $DataChanged and the dialect's own deferred
	 * "changed time not yet flushed" flag (PostgresDialect::$DbChangedPending) are set the
	 * moment a write statement reaches the database - see ExecuteDbStatement() and the
	 * query callback in GetDbConnection() - with no knowledge of whether the transaction
	 * that write is part of will ever commit. Without this, a refused write still advanced
	 * GET /api/system/db-changed-time and republished the MQTT state snapshot at request
	 * end, even though nothing committed.
	 *
	 * The snapshot is taken fresh on every call that finds no transaction open, not once per
	 * request, which is what makes a request with several separate top-level transactions
	 * behave correctly: a later transaction's own refusal restores the flags to what an
	 * earlier one's *commit* already left them as, rather than to "nothing happened yet".
	 * The flags mean "something committed", not "nothing failed".
	 *
	 * A nested (joining) call needs no restore logic of its own: it has no catch here at
	 * all, so an inner $work() throwing simply propagates - uncaught at every joining
	 * level - up to this same outermost catch block, wherever in the call graph it
	 * originated. One snapshot and one restore, both at the outermost level, therefore
	 * cover an inner rollback-then-rethrow exactly as they cover a throw from the outermost
	 * $work() itself.
	 *
	 * **Once the caller is authenticated, the transaction first establishes who it acts for**
	 * (SetPrincipal()). A refusal ends the request: it is an \Error, which no controller
	 * turns into an answer about what the caller sent.
	 *
	 * @see DatabaseDialect::WithMigrationLock() The per-engine locking used around migrations
	 * @param callable $work Receives no arguments; its return value is passed through
	 * @return mixed Whatever $work returns
	 * @throws \Throwable Whatever $work throws, after the transaction is rolled back
	 */
	public function InTransaction(callable $work)
	{
		$pdo = $this->GetDbConnectionRaw();

		if ($pdo->inTransaction())
		{
			return $work();
		}

		$dialect = $this->GetDialect();
		$dataChangedBeforeTransaction = self::$DataChanged;
		$pendingChangeBeforeTransaction = $dialect->CapturePendingChangeState();

		try
		{
			$dialect->BeginTransaction($pdo, self::$Principal);

			$result = $work();

			// Still inside the transaction, and only for the outermost caller: this is the
			// one moment where the whole unit of work is done and none of it is committed
			// yet. Anything that has to be written exactly once per transaction, describing
			// its final state, belongs here - see RegisterBeforeOutermostCommit().
			$this->RunBeforeOutermostCommit();

			// Inside the try, not after it: a commit that itself fails (a constraint
			// deferred to commit time, a connection dropped between here and the server)
			// must restore the flags exactly like any other failure to make this
			// transaction's writes durable - see this method's docblock.
			$pdo->commit();
		}
		catch (\Throwable $ex)
		{
			// Guarded because a statement can abort the transaction on its own (SQLite
			// does this on some errors), and rolling back a transaction that is no longer
			// open would replace the real exception with a misleading one.
			if ($pdo->inTransaction())
			{
				$pdo->rollBack();
			}

			// The listeners describe a transaction that is not happening, so nothing may
			// carry over into whatever this request does next
			self::$BeforeOutermostCommitListeners = [];

			// Same reasoning: a transaction that did not happen must not leave behind a
			// change signal it alone set - see this method's docblock.
			self::$DataChanged = $dataChangedBeforeTransaction;
			$dialect->RestorePendingChangeState($pendingChangeBeforeTransaction);

			throw $ex;
		}

		return $result;
	}

	/**
	 * Runs one write in the open transaction, or in one of its own when there is none, so that
	 * every write says which request it belongs to and whom it acts for (ADR-0062 decision 2).
	 * Every LessQL write and every ExecuteDbStatement() write comes through here. Several writes
	 * that belong together still need one InTransaction() around them.
	 *
	 * @param callable $run Executes the write
	 * @return mixed Whatever $run returns
	 */
	private function RunWrite(callable $run)
	{
		return self::$AuthenticationUpkeepDepth > 0 ? $run() : $this->InTransaction($run);
	}

	/**
	 * Runs writes that authentication makes about itself: when a credential was last used, and the
	 * count of failed logins. They stay outside a transaction, because they would add one to
	 * nearly every page view and the caller is not known until they are done.
	 *
	 * @return mixed Whatever $work returns
	 */
	public function RunAsAuthenticationUpkeep(callable $work)
	{
		self::$AuthenticationUpkeepDepth++;

		try
		{
			return $work();
		}
		finally
		{
			self::$AuthenticationUpkeepDepth--;
		}
	}

	/**
	 * Runs work that reads or writes a credential, with tracing and plan capture off until it is done
	 * (ADR-0062 decision 5): a trace line comes with the text of the statement it was written in, and a
	 * plan with its values. That holds for the open transaction and for one that $work opens. Without
	 * a traced request it only calls $work.
	 *
	 * @return mixed Whatever $work returns
	 */
	public function RunCredentialWork(callable $work)
	{
		$pdo = self::$DbConnectionRaw;
		$before = RequestTrace::IsActive() && $pdo?->inTransaction() ? $this->GetDialect()->SuspendTracing($pdo) : null;
		RequestTrace::EnterCredentialWork();

		try
		{
			return $work();
		}
		finally
		{
			RequestTrace::LeaveCredentialWork();

			if ($before !== null && $pdo->inTransaction())
			{
				try
				{
					$this->GetDialect()->ResumeTracing($pdo, $before);
				}
				catch (\PDOException)
				{
					// The transaction has failed. It ends, or goes back to a savepoint, and either puts
					// the settings back. The failure to report is the one $work met.
				}
			}
		}
	}

	/**
	 * Runs one statement that has a credential, or its hash, among its values. They are bound and never
	 * part of the text, because PostgreSQL logs the text of a statement that fails, traced or not.
	 */
	public function ExecuteCredentialStatement(string $sql, #[\SensitiveParameter] array $params): \PDOStatement
	{
		$this->LogQuery($sql, []);
		$execute = fn () => $this->RunCredentialWork(fn () => $this->GetDialect()->RunBound($this->GetDbConnectionRaw(), $sql, $params));
		$statement = $this->GetDialect()->IsWriteStatement($sql) ? $this->RunWrite($execute) : $execute();
		$this->TrackRawWrite($sql);

		return $statement;
	}

	/**
	 * The row ExecuteCredentialStatement() returns, as LessQL would have returned it, or null.
	 *
	 * @param string $table The table the row, which has all of its columns, is of
	 * @return \LessQL\Row|null
	 */
	public function FetchCredentialRow(string $table, string $sql, #[\SensitiveParameter] array $params)
	{
		$row = $this->ExecuteCredentialStatement($sql, $params)->fetch(\PDO::FETCH_ASSOC);

		return $row === false ? null : $this->GetDbConnection()->createRow($table, $row)->setClean();
	}

	/**
	 * Runs $run, which executes $sql, so that a statement reading the acting user's settings
	 * sees that user (issue #1183, ADR-0059 decision 8).
	 *
	 * The acting user reaches the database as a transaction-local setting, never a session
	 * one: a session setting outlives the request on a reused connection, and under a
	 * transaction-mode pooler the next transaction on that server session can belong to a
	 * different client. So:
	 *
	 * - A statement that does not read user settings runs exactly as before; that is most
	 *   statements. So does one outside a transaction when there is no acting user.
	 * - A statement that does, outside any transaction, runs in an InTransaction() of its
	 *   own, which establishes the context after BEGIN and before the statement. pdo_pgsql
	 *   buffers a result set when the statement executes, so a caller reading it after the
	 *   commit reads the same rows.
	 * - Inside a transaction, whoever opened it, the context is established again before
	 *   every such statement. Establishing it once per transaction would be one round trip
	 *   cheaper per read, but a ROLLBACK TO SAVEPOINT can undo a setting made after the
	 *   savepoint, and nothing here sees savepoints or a transaction opened on the PDO
	 *   directly (DatabaseMigrationService, TimestampMigration). Statements that read no
	 *   setting, which is nearly every write, pay nothing.
	 *
	 * The context is for display settings. It is not a trusted actor identity and nothing
	 * may authorize on it (#1179).
	 *
	 * @param string $sql The statement, or text containing every name it will reference
	 * @param callable $run Executes the statement and returns its result
	 * @return mixed Whatever $run returns
	 */
	public function WithActingUserContext(string $sql, callable $run)
	{
		if (!$this->GetDialect()->ReadsActingUserSettings($sql))
		{
			return $run();
		}

		$pdo = $this->GetDbConnectionRaw();

		if (!$pdo->inTransaction())
		{
			// A transaction this statement would open carries no acting user, so with none
			// to establish there is nothing to open one for.
			if (self::$ActingUserId === null)
			{
				return $run();
			}

			return $this->InTransaction(fn() => $this->WithActingUserContext($sql, $run));
		}

		// Set even when there is no acting user: an earlier statement in this transaction
		// may have established one, and "no acting user" must not read as that one.
		$this->GetDialect()->SetTransactionUserId($pdo, self::$ActingUserId);

		return $run();
	}

	/**
	 * Serialises stock bookings of one product against each other (issue #458): takes
	 * DatabaseDialect::LockProductStock()'s transaction scoped advisory lock, which every
	 * StockService booking path calls before reading the stock state its decision depends
	 * on, and holds until whichever transaction is currently open commits or rolls back -
	 * see that method for why it is transaction rather than session scoped.
	 *
	 * Requires a transaction already open, and throws rather than silently taking a lock
	 * that would provide no protection: a transaction scoped lock taken with no transaction
	 * open releases as soon as the statement finishes, before the caller's very next line
	 * runs, which is indistinguishable from not locking at all except that it looks like it
	 * worked.
	 *
	 * @param int $productId
	 * @return void
	 * @throws \LogicException When called with no transaction open
	 */
	public function LockProductStock(int $productId): void
	{
		$pdo = $this->GetDbConnectionRaw();

		if (!$pdo->inTransaction())
		{
			throw new \LogicException('LockProductStock() requires a transaction already open - a transaction scoped advisory lock taken outside one releases immediately and protects nothing');
		}

		$this->GetDialect()->LockProductStock($pdo, $productId);
	}

	/**
	 * Blocks writes to quantity_unit_conversions until the caller's transaction ends; see
	 * DatabaseDialect::LockQuantityUnitConversionWrites().
	 *
	 * @return void
	 * @throws \LogicException When called with no transaction open
	 */
	public function LockQuantityUnitConversionWrites(): void
	{
		$pdo = $this->GetDbConnectionRaw();

		if (!$pdo->inTransaction())
		{
			throw new \LogicException('LockQuantityUnitConversionWrites() requires a transaction already open - a transaction scoped lock taken outside one releases immediately and protects nothing');
		}

		$this->GetDialect()->LockQuantityUnitConversionWrites($pdo);
	}

	/**
	 * LockProductStock() for every product id in $productIds, in ascending order.
	 *
	 * The ascending order is load-bearing, not cosmetic: it is what a caller touching more
	 * than one product in one transaction (MergeProducts(), RecipesService::ConsumeRecipe()
	 * consuming several ingredients) uses to avoid deadlocking against another such caller
	 * whose product set overlaps but was read in a different order. Two callers that both
	 * lock ascending always request their first conflicting lock in the same order, so one
	 * always waits behind the other rather than each holding what the other needs.
	 *
	 * @param int[] $productIds
	 * @return void
	 * @throws \LogicException When called with no transaction open
	 */
	public function LockProductsStock(array $productIds): void
	{
		$ids = array_unique(array_map('intval', $productIds));
		sort($ids);

		foreach ($ids as $id)
		{
			$this->LockProductStock($id);
		}
	}

	/**
	 * Registers work to run once, inside the outermost transaction, just before it commits.
	 *
	 * The problem this solves is that "once per transaction" has no other honest seam. The
	 * call graph nests - RecipesService::ConsumeRecipe wraps ConsumeProduct and AddProduct,
	 * OpenProduct delegates to TransferProduct, UndoTransaction loops over UndoBooking - and
	 * InTransaction() deliberately lets an inner call join the outer one. So a side effect
	 * written at the end of an inner method runs several times per transaction, each time
	 * describing a state that is real only in the middle of the work: intermediate stock
	 * amounts, bookings not yet undone. That is fine for something idempotent and wrong for
	 * anything that records what happened, which is what plan 18's outbox does.
	 *
	 * Listeners run in registration order, before the commit rather than after, so whatever
	 * they write is part of the same transaction and a rollback takes it with them. They are
	 * cleared once run, and cleared again on rollback: a listener describes a transaction
	 * that either committed or did not happen, and must never leak into the next one.
	 *
	 * A listener throwing aborts the transaction, deliberately. It is running as part of the
	 * unit of work, not beside it.
	 *
	 * Keyed, so that a caller invoked many times inside one transaction registers once. The
	 * key is the caller's to choose and is how "one event per transaction id" is expressed.
	 *
	 * **Called with no transaction open, the work runs immediately** - see the body for why
	 * that is the honest reading of "before the outermost commit" rather than a fallback.
	 *
	 * This is process state for the length of one transaction, not between requests, and not
	 * the cold-start problem ADR-0007 forbids.
	 *
	 * @param string $key Identifies the work; a second registration under the same key is ignored
	 * @param callable $work Receives no arguments; its return value is discarded
	 */
	public function RegisterBeforeOutermostCommit(string $key, callable $work): void
	{
		// No transaction open means there is no later moment to wait for: this call site is
		// already the end of a unit of work that happens to consist of autocommitted
		// statements, so its "outermost commit" is now. Running it immediately is the
		// degenerate case rather than a special one.
		//
		// The alternative - storing it anyway - fails twice over and silently. Nothing would
		// ever run it, so the work is lost; and it would sit in the static array until the
		// next unrelated InTransaction() in the same process picked it up and ran it there,
		// describing a unit of work that committed long before. Throwing instead would be
		// worse than either: a caller that books outside a transaction still has to get its
		// event, and refusing would turn a working write path into a failing one.
		if (!$this->GetDbConnectionRaw()->inTransaction())
		{
			$work();

			return;
		}

		if (array_key_exists($key, self::$BeforeOutermostCommitListeners))
		{
			return;
		}

		self::$BeforeOutermostCommitListeners[$key] = $work;
	}

	/**
	 * Runs and clears the registered listeners.
	 *
	 * Taken and cleared before running rather than after, so that a listener which itself
	 * registers something cannot loop - and so that a listener throwing leaves nothing
	 * behind for the next transaction to pick up.
	 */
	private function RunBeforeOutermostCommit(): void
	{
		$listeners = self::$BeforeOutermostCommitListeners;
		self::$BeforeOutermostCommitListeners = [];

		foreach ($listeners as $work)
		{
			$work();
		}
	}

	/**
	 * Records which user this request acts for, so that SQL resolving user settings
	 * (PostgreSQL's victual_user_setting()) resolves them for that user. Nothing is sent to
	 * the database here: WithActingUserContext() establishes the user transaction-locally,
	 * before each statement that reads a setting (issue #1183).
	 *
	 * @param int|null $userId Null: no acting user, which victual_user_setting() resolves
	 *                         as user 1 (ADR-0059 open question 1)
	 */
	public function SetCurrentUserId($userId)
	{
		self::$ActingUserId = $userId === null ? null : intval($userId);
	}

	/**
	 * Records the credential this request was authenticated with. InTransaction() has the
	 * database establish it at the start of every transaction from here on (ADR-0063). Not
	 * called for a request nobody is authenticated for, or by a command: their transactions
	 * act for nobody.
	 */
	public function SetPrincipal(?PrincipalReference $principal): void
	{
		self::$Principal = $principal;
	}

	/** The credential this request's transactions act through, or null when they act for nobody. */
	public function GetPrincipal(): ?PrincipalReference
	{
		return self::$Principal;
	}

	/**
	 * Overrides the "db changed time", used to restore it after bookkeeping writes
	 * (e.g. API key last-used stamps) that must not count as data changes.
	 *
	 * @param string $dateTime "Y-m-d H:i:s"
	 */
	public function SetDbChangedTime($dateTime)
	{
		$this->GetDialect()->SetDbChangedTime($this->GetDbConnectionRaw(), $dateTime);

		// Restoring the changed time is how a bookkeeping write says "this was not a data
		// change". The dirty flag means the same thing, so it is cleared here rather than
		// left to a second, separate call that could be forgotten - and it is cleared after
		// the dialect call, because on engines that keep the changed time in a table the
		// restore is itself an UPDATE which has just set the flag again.
		self::$DataChanged = false;
	}

	/**
	 * Runs $work with change tracking suppressed, so the rows it writes never count as a
	 * data change in the first place.
	 *
	 * **This is not the snapshot-and-restore idiom, and the difference is the point.**
	 * SessionService and ApiKeyService hide their last-used stamps by reading the changed
	 * time, writing, and putting the old value back. That is safe only while nothing else
	 * can write between the read and the restore, and for plan 18's publish and drain
	 * nothing guarantees that: another request can commit real data and flush a newer
	 * `system_db_changed_time` inside the window, and the restore then overwrites it with a
	 * stale snapshot. A client polling `GET /api/system/db-changed-time` would never see
	 * that committed change - it does not poll a version, it polls a timestamp, and the
	 * timestamp went backwards. The publication lock does not close this: it serializes
	 * publishers, not the application writes happening beside them.
	 *
	 * So nothing shared is touched at all. While the depth is above zero the query callback
	 * and ExecuteDbStatement skip both halves of change tracking - the dialect's
	 * MarkDbChanged() and this service's dirty flag - so the changed time is never advanced
	 * and therefore never has to be put back. A real data change recorded *before* the
	 * bookkeeping work also survives it, which the restore idiom did not manage:
	 * SetDbChangedTime() clears the dirty flag outright.
	 *
	 * **The residual is SQLite's, and it is the one engine where it costs nothing.** There
	 * the changed time *is* the database file's modification time, which the operating
	 * system advances when the write lands, with no PHP involved to suppress. Hiding a write
	 * from it means rewinding it, which is the hazard above; so it is not hidden, and a
	 * ledger or outbox row can advance the changed time on SQLite. That is at worst one
	 * redundant client refetch, and almost never even that: these writes only happen on the
	 * back of a request that already changed data, or during a backlog drain on an engine
	 * [ADR-0008](../docs/adr/0008-postgresql-only-runtime-engine.md) retires from runtime
	 * use and which has no concurrent writer to be wrong about. The two last-used stamps
	 * deliberately keep the old idiom: they fire on *every* authenticated read, so letting
	 * them advance the file modification time would make SQLite's changed time useless
	 * rather than slightly noisy, and their window is a single statement inside one request.
	 *
	 * Reentrant: an inner call finishing leaves an outer one still suppressed.
	 *
	 * @param callable $work Receives no arguments; its return value is passed through
	 * @return mixed Whatever $work returns
	 * @throws \Throwable Whatever $work throws, after suppression is lifted
	 */
	public function RunAsBookkeeping(callable $work)
	{
		self::$BookkeepingDepth++;

		try
		{
			return $work();
		}
		finally
		{
			self::$BookkeepingDepth--;
		}
	}

	/**
	 * Whether a RunAsBookkeeping() call is currently on the stack, in which case writes
	 * reaching the database are not data changes.
	 */
	public function IsBookkeeping(): bool
	{
		return self::$BookkeepingDepth > 0;
	}

	/**
	 * Advances the changed time (GET /api/system/db-changed-time) on behalf of a write that
	 * did not pass through LessQL, so the query callback never saw it.
	 *
	 * Most writes reach the database through LessQL and are noticed by the callback in
	 * GetDbConnection(). Code that prepares its own statements on the raw connection is
	 * invisible to that callback, so a client polling the changed time would keep showing
	 * stale data after it. Such code calls this once its transaction has committed.
	 *
	 * Deliberately narrower than the callback: it does not call MarkDataChanged(), because
	 * that flag exists to trigger the request-end MQTT and Influx publications, and only
	 * stock state is published. Under RunAsBookkeeping() it does nothing, exactly as the
	 * callback does not.
	 */
	public function MarkDbChanged(): void
	{
		if ($this->IsBookkeeping())
		{
			return;
		}

		$dialect = $this->GetDialect();

		if ($dialect->RequiresChangeTracking())
		{
			$dialect->MarkDbChanged($this->GetDbConnectionRaw());
		}
	}

	/**
	 * Records that this request wrote data, as opposed to having only read or having written
	 * a bookkeeping row (see RunAsBookkeeping(), under which this is not reached at all, and
	 * SetDbChangedTime(), which clears it again).
	 *
	 * Deliberately the same question DatabaseDialect::MarkDbChanged() answers for
	 * GET /api/system/db-changed-time, and deliberately maintained here rather than on the
	 * dialect: SQLite's dialect has nothing to do for the changed time (the file
	 * modification time is the changed time) and would never be asked.
	 */
	public function MarkDataChanged()
	{
		self::$DataChanged = true;
	}

	/**
	 * Whether this request has written data. Used by the request-end MQTT publish to skip
	 * reads entirely; a request that wrote nothing has nothing new to say.
	 */
	public function HasDataChanged(): bool
	{
		return self::$DataChanged;
	}

	/**
	 * Returns the singleton instance of this service.
	 *
	 * @return self
	 */
	public static function GetInstance()
	{
		if (self::$instance == null)
		{
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Test-only: resets everything here that is bound to a connection/schema, so a new
	 * PHPUnit test class attaching its own schema (see PgsqlSchemaTestCase) does not inherit
	 * the previous class's dirty-data flag, before-commit listeners, or dialect instance.
	 *
	 * $Dialect is dropped rather than reused because PostgresDialect keeps its own pending
	 * "changed time not yet flushed" flag as instance state ($DbChangedPending) - the same
	 * shape of hazard BaseService::$Instances has, one level down, on the one dialect object
	 * this class caches. Recreating it is simpler than adding a matching
	 * ResetInstancesForTest() to every DatabaseDialect implementation for a flag that is
	 * cheaper to throw away with the object that owns it; GetDialect() lazily builds a fresh
	 * one on next use.
	 *
	 * Deliberately leaves $instance, $ShutdownHandlerRegistered, $BookkeepingDepth,
	 * $DbConnection and $DbConnectionRaw alone: the shutdown handler must stay registered
	 * only once per process; $BookkeepingDepth is a call-stack depth incremented and
	 * decremented in the same try/finally (RunAsBookkeeping()), so it is always back to zero
	 * between test classes and holds no schema-bound data to leak; and PgsqlSchemaTestCase
	 * installs the new connection itself, by reflection, before calling this - only the test
	 * harness knows the new PDO to install, so there is nothing generic this method could do
	 * for either field.
	 *
	 * Called from PgsqlSchemaTestCase::setUpBeforeClass() only, after the new connection is
	 * installed and before DatabaseMigrationService::MigrateDatabase() runs against it.
	 *
	 * @internal Test support only
	 */
	public static function ResetForTest(): void
	{
		self::$Dialect = null;
		self::$DataChanged = false;
		self::$BeforeOutermostCommitListeners = [];
		self::$ActingUserId = null;
	}

	/**
	 * Query logging is opt-in: dev mode plus an existing <data path>/sql.log file.
	 */
	private function IsQueryLoggingEnabled(): bool
	{
		return VICTUAL_MODE === 'dev' && file_exists(VICTUAL_DATAPATH . '/sql.log');
	}

	private function LogQuery(string $sql, array $params)
	{
		if (!$this->IsQueryLoggingEnabled())
		{
			return;
		}

		$logFilePath = VICTUAL_DATAPATH . '/sql.log';

		$line = $sql;
		if (!empty($params))
		{
			$line .= ' #### ' . implode(';', $params);
		}

		file_put_contents($logFilePath, $line . PHP_EOL, FILE_APPEND);
	}

	/** Check after the FPM response so a publisher outage cannot delay readiness. */
	public function SchedulePublisherReadinessCheck(): void
	{
		if (MqttStatePublicationService::IsEnabled())
		{
			$this->CheckPublisher = true;
			$this->RegisterShutdownHandler();
		}
	}

	/**
	 * Registers a once-per-request shutdown handler which hands the response off where the
	 * runtime allows it, flushes a pending "db changed" mark to the database (a no-op for
	 * dialects that write immediately), and then runs the after-commit publishes - the MQTT
	 * state snapshot and the InfluxDB booking events - when the request has work for them.
	 */
	private function RegisterShutdownHandler()
	{
		if (self::$ShutdownHandlerRegistered)
		{
			return;
		}

		self::$ShutdownHandlerRegistered = true;

		// Dialects which track the changed time in a table batch it into a single write
		register_shutdown_function(function ()
		{
			// Everything below this line happens after the response has been produced, and
			// the two outbound publishes at the end of it are bounded by their own connect
			// timeouts rather than by anything fast. Under php-fpm this hands the response
			// to the web server first, so an unreachable broker costs the pod a moment and
			// costs the caller nothing. The function only exists under FPM; under mod_php or
			// the built-in server there is nothing to hand off to and the timeouts are on
			// the response, which is the honest limit of what can be done here.
			if (function_exists('fastcgi_finish_request'))
			{
				fastcgi_finish_request();
			}

			try
			{
				if (self::$DbConnectionRaw !== null)
				{
					$this->GetDialect()->FlushDbChangedTime(self::$DbConnectionRaw);
				}
			}
			catch (\Exception $ex)
			{
				// A failure here must never turn an otherwise successful request into an error
			}

			if ($this->CheckPublisher)
			{
				PublisherSession::CheckReadiness();
			}
			$this->RunRequestEndPublishes();
		});
	}

	/**
	 * The after-commit seam for plan 18: the end of the request is the first moment every
	 * transaction is provably closed, and the dirty flag is the same "really changed" test
	 * the changed time uses, so reads and bookkeeping writes cost nothing here. Named
	 * directly rather than through a listener registry because there is no boot event to
	 * register one at, and holding one in process memory between requests is what ADR-0007
	 * forbids. Everything past the transaction check catches its own failures.
	 *
	 * Broken out of RegisterShutdownHandler()'s closure so a test can invoke it directly - a
	 * closure registered with register_shutdown_function() only ever runs at the real end of
	 * the PHP process, which is not something a test can trigger on demand.
	 */
	private function RunRequestEndPublishes(): void
	{
		// The application publishes, not the caller, whose session this request may have ended
		$this->SetPrincipal(null);

		// Two independent pieces of evidence that there is work to do, not one. The dirty
		// flag covers everything that writes through this service; the outbox covers the
		// InfluxDB events specifically, which are recorded at StockService's entrypoints and
		// would otherwise be lost whenever nothing installed the query callback - a SQLite
		// database with MQTT off, for instance.
		//
		// Asking the outbox costs one indexed query per request, and only when InfluxDB is
		// configured on (HasBookings() returns false on a constant read otherwise). That is
		// deliberate rather than merely tolerable: it is what lets a request that booked
		// nothing deliver what an earlier failed attempt left behind, so a queue drains
		// itself once the endpoint comes back rather than waiting for somebody to notice.
		if (!self::$DataChanged && !BookingEventPublisher::HasBookings())
		{
			return;
		}

		// A snapshot published from inside a transaction that then rolls back is a lie that
		// persists in a retained topic, and a time series point written for a booking that
		// rolled back is a number nothing will ever correct. An open transaction here means
		// something escaped InTransaction()'s rollback, so the honest thing is to skip both
		// and say so.
		if (self::$DbConnectionRaw !== null && self::$DbConnectionRaw->inTransaction())
		{
			error_log('Victual: skipped the after-commit MQTT publish and InfluxDB write because a database transaction was still open at the end of the request');

			return;
		}

		// Isolated in its own try/catch, matching FlushDbChangedTime() above: a failure in
		// one request-end step must never prevent the other. Without this, an uncaught
		// throwable from the MQTT publish (see MqttStatePublicationService's own no-throw
		// contract, which the publication lock could still escape) would skip the InfluxDB
		// drain below it until some later request happened to trigger one.
		try
		{
			if (self::$DataChanged)
			{
				$this->PublishMqttForRequestEnd();
			}
		}
		catch (\Throwable $ex)
		{
			error_log('Victual: the request-end MQTT publish failed: ' . $ex->getMessage());
		}

		try
		{
			$this->DrainInfluxForRequestEnd();
		}
		catch (\Throwable $ex)
		{
			error_log('Victual: the request-end InfluxDB outbox drain failed: ' . $ex->getMessage());
		}
	}

	/**
	 * Calls MqttStatePublicationService::PublishForRequestEnd().
	 *
	 * A protected seam rather than a direct static call in RunRequestEndPublishes(), so a
	 * test can override it to inject a failure and prove that the InfluxDB drain which
	 * follows it survives that failure - the isolation this method exists for - without
	 * needing a real database failure to reach this deep.
	 *
	 * @return bool True when a snapshot was published
	 */
	protected function PublishMqttForRequestEnd(): bool
	{
		return MqttStatePublicationService::PublishForRequestEnd();
	}

	/**
	 * Calls BookingEventPublisher::WriteForRequestEnd(). See PublishMqttForRequestEnd() for
	 * why this is a seam rather than a direct call.
	 *
	 * @return bool True when a batch was delivered
	 */
	protected function DrainInfluxForRequestEnd(): bool
	{
		return BookingEventPublisher::WriteForRequestEnd();
	}
}
