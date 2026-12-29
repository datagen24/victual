<?php

namespace Victual\Middleware;

use Victual\Services\Database\DatabaseDialect;
use Victual\Services\Database\Schema\ManagedSchema;
use Victual\Services\Database\Schema\RoleBinding;
use Victual\Services\Database\Schema\RoleNames;
use Victual\Services\Database\Schema\SchemaState;
use Victual\Services\DatabaseMigrationService;
use Victual\Services\DatabaseService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;

/**
 * Refuses to serve when the database schema and the code disagree.
 *
 * Migrations no longer happen inside a request by default, which leaves an obvious
 * question: what does the application do when it boots against a database that has not
 * been migrated yet, or against one migrated by a newer version than the deployed code?
 * Silently serving is the worst of the options - it breaks later, somewhere else, in a
 * way whose cause is nowhere near its symptom. So it fails fast, with a message naming
 * what is missing and how to fix it (plan 10, question 6).
 *
 * **The comparison is of sets, not of maxima.** Q6's response called for one
 * SELECT MAX(migration); a review of this plan's pull request showed that is not a schema
 * version. Migrations reach master in the order their pull requests merge, so a database
 * can hold 0257 and 0259 without ever having run 0258 - and its maximum is then 259, the
 * same as a database that ran everything. The gate would report a schema that is missing
 * a table as current, and would go on doing so forever, because nothing about the
 * maximum ever changes again. Comparing every required migration against every applied
 * one is the same one query, cannot be fooled by merge order, and names the holes it
 * finds so an operator can act on them.
 *
 * The check is unconditional. Knowing whether the schema matches is not something a
 * deployment should be able to switch off, because the answer is what makes every other
 * failure legible. It costs one memoized SELECT per request and one more for the digest,
 * the release row and the login.
 *
 * A database that is *ahead* of the code fails too. That is the rollback case - a deploy
 * reverted to an older image against a database a newer one already migrated - and it is
 * precisely as unserveable as being behind, while looking much more like everything is
 * fine.
 *
 * **The numbers are not the whole schema** (ADR-0060). Views, functions and triggers have a
 * file each and no number, so the digest of the files the database was given is compared
 * with the digest of this image's. And a release too large for one transaction commits in
 * batches: while its row is in schema_release nothing is served, even at a moment when
 * every number matches.
 *
 * **Nor may the application serve as the wrong database login** (ADR-0063 decision 3). A
 * superuser, or a login that is not the application's own, would be refused at the first
 * transaction of every authenticated request, so it is refused here instead, with the cause.
 * The login's name and SUPERUSER are checked on every request, in the statement that reads the
 * digest. PHP has no start of its own to check the rest at, so /login does, which is the page
 * a readiness probe asks for. The database refuses every one of these at each transaction.
 *
 * 503 rather than 500 because the condition is transient and operational: nothing is
 * broken, something has not been run yet. It is the one status decision made here before
 * [11](../docs/plans/11-api-error-handling.md) exists, and 11 should inherit it rather
 * than revisit it.
 */
class SchemaVersionMiddleware extends BaseMiddleware
{
	public function __invoke(Request $request, RequestHandler $handler): Response
	{
		$dialect = DatabaseService::GetInstance()->GetDialect();

		// Only "the migrations table does not exist" is an answer about the schema; every
		// other database failure means this check could not be made at all, and the
		// service says so by throwing rather than by reporting an empty database. The two
		// need different responses, because "run the migrations" is actively misleading
		// advice to somebody whose database is unreachable.
		try
		{
			$service = DatabaseMigrationService::GetInstance();
			$missing = $service->GetMissingMigrationNumbers($dialect);
			$unknown = $service->GetUnknownMigrationNumbers($dialect);
			$applied = $service->GetAppliedMigrationNumber();
			$managed = $this->ManagedSchemaState($dialect, str_ends_with($request->getUri()->getPath(), '/login'));
		}
		catch (\PDOException $ex)
		{
			return $this->DatabaseUnavailable($dialect, $ex);
		}

		if ($managed['release'] !== null)
		{
			return $this->PlainText(503, $this->DescribeReleaseInProgress($managed['release']));
		}

		if (empty($missing) && empty($unknown))
		{
			if ($dialect->GetName() !== 'pgsql')
			{
				return $handler->handle($request);
			}

			if ($managed['digest'] !== ManagedSchema::DigestOfThisImage())
			{
				return $this->PlainText(503, $this->DescribeObjectMismatch());
			}

			$login = RoleBinding::LoginProblem($managed, RoleNames::FromConfiguration());

			return $login === null ? $handler->handle($request) : $this->LoginRefused(...$login);
		}

		return $this->PlainText(503, $this->DescribeMismatch($dialect, $applied, $missing, $unknown));
	}

	/** @return array{release: ?string, digest: ?string, login?: string, bypasses?: ?string, may_forge?: bool} See SchemaState::ForRequest() */
	private function ManagedSchemaState(DatabaseDialect $dialect, bool $starting): array
	{
		$unknown = ['release' => null, 'digest' => null];

		if ($dialect->GetName() !== 'pgsql')
		{
			return $unknown;
		}

		try
		{
			return SchemaState::ForRequest(DatabaseService::GetInstance()->GetDbConnectionRaw(), $starting);
		}
		catch (\PDOException $ex)
		{
			// The tables arrive with migration 0322. A database without them is behind, which the
			// numbers say.
			if ($dialect->IsMissingTableError($ex))
			{
				return $unknown;
			}

			throw $ex;
		}
	}

	private function DescribeReleaseInProgress(string $version): string
	{
		return 'Victual cannot serve requests: the database is part-way through an upgrade.' . PHP_EOL . PHP_EOL
			. '  Release in progress: ' . $version . PHP_EOL . PHP_EOL
			. 'The upgrade commits in several steps, and this ends when the last one has.' . PHP_EOL
			. 'If no migration is running any more, it was interrupted. Run' . PHP_EOL . PHP_EOL
			. '    php bin/victual-migrate' . PHP_EOL . PHP_EOL
			. 'again: it continues after the last step that finished. An upgrade that was' . PHP_EOL
			. 'interrupted cannot be undone by deploying the older version.' . PHP_EOL;
	}

	/**
	 * The roles' names go to the log and not into the answer, which is sent before anybody is
	 * authenticated; dev mode shows them, as DatabaseUnavailable() does the driver's message.
	 */
	private function LoginRefused(string $cause, string $named): Response
	{
		error_log('Victual cannot serve requests: ' . $named);

		return $this->PlainText(503, 'Victual cannot serve requests: ' . (VICTUAL_MODE === 'dev' ? $named : $cause) . '.' . PHP_EOL . PHP_EOL
			. 'Set DB_USER to the application login that deploy/postgres/roles.sql creates. If your' . PHP_EOL
			. 'deployment names its roles differently, set DB_ROLE_PREFIX or DB_ROLE_APP to match.' . PHP_EOL
			. 'The server log names both roles. No setting turns this check off.' . PHP_EOL);
	}

	private function DescribeObjectMismatch(): string
	{
		return 'Victual cannot serve requests: the database schema does not match this code.' . PHP_EOL . PHP_EOL
			. 'Every migration has been applied, and the database\'s views, functions and' . PHP_EOL
			. 'triggers are those of another build of Victual. Run' . PHP_EOL . PHP_EOL
			. '    php bin/victual-migrate' . PHP_EOL . PHP_EOL
			. 'with the version you want to serve. It changes nothing, and says so, when the' . PHP_EOL
			. 'database holds those of a newer build; going back to an older one needs' . PHP_EOL
			. '--allow-object-downgrade.' . PHP_EOL;
	}

	/**
	 * The plain text body of the 503: what is wrong, in which direction, which migrations
	 * it is about, and what to do about it. A failure that has to be looked up somewhere
	 * else is a failure that gets guessed at instead.
	 *
	 * @param int[] $missing Required by this engine, not recorded in the database
	 * @param int[] $unknown Recorded in the database, unknown to this engine
	 */
	private function DescribeMismatch(DatabaseDialect $dialect, int $applied, array $missing, array $unknown): string
	{
		$message = 'Victual cannot serve requests: the database schema does not match this code.' . PHP_EOL . PHP_EOL;
		$message .= '  Database: highest applied migration ' . $applied
			. ($applied === 0 ? ' (nothing migrated yet)' : '') . PHP_EOL;
		$message .= '  Code:     latest migration ' . DatabaseMigrationService::GetLatestMigrationNumber($dialect)
			. ' (' . $dialect->GetName() . ')' . PHP_EOL . PHP_EOL;

		if (!empty($missing))
		{
			// Listed rather than counted, and listed even when the highest numbers agree:
			// a hole below the maximum is the case a maximum cannot see, and the numbers
			// are what an operator needs to tell "nothing has run here" from "one
			// migration was skipped".
			$message .= 'Missing from the database: ' . $this->SummariseNumbers($missing) . PHP_EOL . PHP_EOL;
			$message .= 'Run' . PHP_EOL . PHP_EOL;
			$message .= '    php bin/victual-migrate' . PHP_EOL . PHP_EOL;
			$message .= 'against it - as a deployment step, before this application serves traffic.' . PHP_EOL;
		}

		if (!empty($unknown))
		{
			if (!empty($missing))
			{
				$message .= PHP_EOL;
			}

			$message .= 'Applied but unknown to this code: ' . $this->SummariseNumbers($unknown) . PHP_EOL . PHP_EOL;
			$message .= 'The database is ahead of the code: it was migrated by a newer version of' . PHP_EOL;
			$message .= 'Victual than the one running here. bin/victual-migrate cannot help:' . PHP_EOL;
			$message .= 'migrations only go forwards. Deploy the newer version again, or restore the' . PHP_EOL;
			$message .= 'database from before it was migrated.' . PHP_EOL;
		}

		return $message;
	}

	/**
	 * The 503 for a database that could not be asked the question at all.
	 *
	 * Deliberately not the mismatch message above, and deliberately not a 500 through the
	 * error middleware either. Not the mismatch message, because telling somebody whose
	 * database is down to run migrations at it sends them in the wrong direction - which
	 * is the defect this response exists to correct. Not the error page, because the
	 * error page renders a template and asks ApplicationService for system information,
	 * which reaches the same unreachable database; a middleware that already answers in
	 * plain text before routing can say what happened without depending on anything that
	 * is failing.
	 *
	 * The driver's own message goes to the log rather than the body, except in dev mode,
	 * for the same reason the error middleware only shows details there: this response is
	 * emitted before authentication, and a connection failure names the host, port and
	 * role. The SQLSTATE is in the body because it identifies the condition without
	 * describing the deployment.
	 */
	private function DatabaseUnavailable(DatabaseDialect $dialect, \PDOException $ex): Response
	{
		error_log('Victual: the database could not be asked for its schema version: ' . $ex->getMessage());

		$sqlState = $ex->errorInfo[0] ?? $ex->getCode();

		$message = 'Victual cannot serve requests: the database could not be queried.' . PHP_EOL . PHP_EOL;
		$message .= '  Driver:   ' . $dialect->GetName() . PHP_EOL;
		$message .= '  SQLSTATE: ' . (is_string($sqlState) && $sqlState !== '' ? $sqlState : 'none reported') . PHP_EOL . PHP_EOL;
		$message .= 'This is not a migration problem: the schema version could not be read at all.' . PHP_EOL;
		$message .= 'Check that the database is running, reachable, and readable by the configured' . PHP_EOL;
		$message .= 'user. The server log holds the driver\'s own message.' . PHP_EOL;

		if (VICTUAL_MODE === 'dev')
		{
			$message .= PHP_EOL . $ex->getMessage() . PHP_EOL;
		}

		return $this->PlainText(503, $message);
	}

	/**
	 * A run of consecutive numbers written as a range, so that "every migration there is"
	 * reads as "1-256" rather than as 256 numbers nobody will count.
	 *
	 * @param int[] $numbers Ascending
	 */
	private function SummariseNumbers(array $numbers): string
	{
		$parts = [];
		$start = null;
		$previous = null;

		foreach ($numbers as $number)
		{
			if ($start === null)
			{
				$start = $previous = $number;
				continue;
			}

			if ($number === $previous + 1)
			{
				$previous = $number;
				continue;
			}

			$parts[] = $start === $previous ? (string)$start : $start . '-' . $previous;
			$start = $previous = $number;
		}

		if ($start !== null)
		{
			$parts[] = $start === $previous ? (string)$start : $start . '-' . $previous;
		}

		return implode(', ', $parts);
	}

	private function PlainText(int $status, string $body): Response
	{
		$response = $this->ResponseFactory->createResponse($status)
			->withHeader('Content-Type', 'text/plain; charset=utf-8');
		$response->getBody()->write($body);

		return $response;
	}
}
