<?php

namespace Victual\Services\Outbox;

use Victual\Services\Time\Instant;

use Victual\Services\BaseService;
use Victual\Services\DatabaseService;

/**
 * The transactional outbox: events written inside the transaction that produced them, and
 * acknowledged only once a consumer has actually taken them.
 *
 * This is the first instance of ADR-0010's contract, and the constitution's workload
 * standard is what it exists to satisfy: every consumer is an at-least-once consumer, every
 * side effect is idempotent or deduplicated, and queues are drained rather than fired and
 * forgotten.
 *
 * The mechanism is one sentence. **Enqueue() is called inside the caller's transaction**, so
 * a rollback takes the event with it and the outbox can never describe something that did
 * not happen; **a drain acknowledges only after the consumer succeeded**, so a crash, a
 * timeout or a rejected write leaves the row for the next attempt. What it buys is that
 * nothing committed is lost; what it costs is that a consumer may see an event twice - which
 * is why the consumer has to be idempotent (see BookingEventPublisher::BuildLines(), where
 * every point carries a unique identity so a redelivered batch overwrites rather than
 * duplicates).
 *
 * **A row is in exactly one of three states**, and the third is the one that is easy to
 * leave out. Undelivered rows are retried. Delivered rows are done. Dead-lettered rows are
 * the ones no version of the consumer will ever be able to read - a payload written by an
 * older shape, or a malformed one - and they need a state of their own because the
 * alternatives are both wrong: acknowledging them discards a committed event silently, and
 * retrying them forever blocks every valid row queued behind them. So they are set aside
 * with last_error saying why, excluded from GetUndelivered(), and left for a person.
 *
 * **Every payload carries a payload_version.** Consumers refuse what they cannot read
 * rather than guessing at it, which is what makes the dead-letter state reachable instead
 * of theoretical.
 *
 * One table, discriminated by event_type, because that record's rule is that consumers may
 * multiply and contracts may not. A second consumer attaches by reading its own event type,
 * not by minting a table of its own.
 *
 * Nothing writes to the outbox unless the consumer for that event type is configured on. An
 * outbox nobody drains is a leak - rows accumulate for a delivery that will never be
 * attempted - so the enabled check belongs at the enqueue site, not only at the drain.
 */
class OutboxService extends BaseService
{
	const EVENT_STOCK_TRANSACTION_BOOKED = 'stock.transaction_booked';
	const EVENT_LABEL_PRINT_REQUESTED = 'label.print_requested';

	/**
	 * The payload shape consumers in this version understand.
	 *
	 * Version 1 was the transaction id alone, with every fact re-read from the ledger at
	 * delivery time - which made redelivery non-idempotent and is why it was replaced.
	 * Version 2 is the self-contained record BookingEventPublisher::CaptureEvent() writes.
	 * A version 1 row is not upgraded in place and not guessed at: it is dead-lettered,
	 * because the facts it needed no longer exist in a form that would reproduce what the
	 * first delivery attempt would have sent.
	 */
	const PAYLOAD_VERSION = 2;

	/**
	 * How many undelivered rows one drain takes. Bounded so that a long outage does not turn
	 * the first request after it into an unbounded batch; what is left is taken by the next
	 * drain.
	 */
	const DRAIN_BATCH_SIZE = 200;

	/** Migration 0326 left the event version NULL for the original PHP producers. */
	public static function DescribeUnsupportedEventVersion(?int $version): ?string
	{
		return $version === null || $version === 1 ? null : 'Unsupported event_version ' . $version;
	}

	/**
	 * Appends an event, to be committed with whatever transaction the caller has open.
	 *
	 * There is no transaction handling here on purpose. The guarantee comes from this INSERT
	 * being part of the caller's transaction, so opening one here would break exactly the
	 * property the outbox exists for.
	 *
	 * @param string $eventType One of the EVENT_* constants
	 * @param array $payload Encoded as JSON; keep it small
	 */
	public function Enqueue(string $eventType, array $payload, ?int $eventVersion = null): int
	{
		$row = $this->DB->outbox()->createRow([
			'event_type' => $eventType,
			'payload' => json_encode($payload),
			'attempts' => 0
		]);
		// The frozen SQLite comparison schema predates event_version.
		if ($eventVersion !== null && DatabaseService::GetInstance()->GetDialect()->GetName() === 'pgsql')
		{
			$row->event_version = $eventVersion;
		}
		$row->save();
		return (int)$row->id;
	}

	/** Append on an explicitly supplied transaction, returning the inserted event identity. */
	public static function EnqueueInTransaction(\PDO $db, string $eventType, array $payload, ?int $eventVersion = null): int
	{
		if (!$db->inTransaction()) throw new \LogicException('Outbox enqueue requires a transaction');
		$query = $db->prepare('INSERT INTO outbox(event_type, event_version, payload, attempts) VALUES (?, ?, ?, 0) RETURNING id');
		$query->execute([$eventType, $eventVersion, json_encode($payload, JSON_THROW_ON_ERROR)]);
		return (int)$query->fetchColumn();
	}

	/**
	 * The undelivered events of one type, oldest first.
	 *
	 * @return array<int, array{id: int, payload: array}>
	 */
	public function GetUndelivered(string $eventType, int $limit = self::DRAIN_BATCH_SIZE): array
	{
		$rows = [];

		foreach ($this->DB->outbox()->where('event_type = :1 AND delivered_at IS NULL AND dead_lettered_at IS NULL', $eventType)->orderBy('id')->limit($limit) as $row)
		{
			// Anything that is not a JSON object becomes an empty array rather than a scalar
			// or null, so the consumer's validation - which takes an array - is what decides
			// what happens to it, and a corrupt row is dead-lettered rather than raising a
			// TypeError that would take the whole drain with it.
			$decoded = json_decode((string)$row['payload'], true);

			$rows[] = [
				'id' => (int)$row['id'],
				'payload' => is_array($decoded) ? $decoded : []
			];
		}

		return $rows;
	}

	/**
	 * The undelivered events of one type, oldest first - locked so that a concurrent drain
	 * skips past whatever this call returns rather than reading it too.
	 *
	 * Issue #510 (M10): GetUndelivered() above has no row claim, so two drains running at
	 * once - two request-end triggers, or a request-end trigger racing
	 * `bin/victual-publish-state --drain` - could each read the same undelivered row and
	 * both deliver it. `PrintAttemptService::Claim()` (PrintAttemptService.php:64) already
	 * answers the equivalent problem for print jobs with `FOR UPDATE OF j SKIP LOCKED` - a
	 * claim on `print_jobs`, not on `outbox` itself, since a print job's own row is what a
	 * concurrent worker could otherwise double-claim. This method's claim is the same idea
	 * applied to the outbox table directly, for BookingEventPublisher's InfluxDB drain, the
	 * only other consumer of undelivered outbox rows.
	 *
	 * **Must be called from inside the caller's own open transaction** (see
	 * DatabaseService::InTransaction()), and the claim only holds for as long as that
	 * transaction stays open: `SKIP LOCKED` makes a second, concurrent call simply skip a
	 * row this one has locked rather than block on it, so the row stops being invisible to
	 * a second drain the moment this transaction commits or rolls back. The caller
	 * therefore has to keep the claim, the delivery attempt, and the eventual
	 * MarkDelivered()/RecordFailure()/DeadLetter() call all inside that same transaction -
	 * see BookingEventPublisher::Drain(), which does exactly that.
	 *
	 * A separate method rather than a change to GetUndelivered()'s own semantics:
	 * GetUndelivered() has exactly one caller (BookingEventPublisher::Drain()) today, but
	 * changing what it means - a plain read becoming one that requires a transaction and
	 * takes locks - is exactly the kind of change #561's `PrintAttemptService::Claim()`
	 * reservation exists to keep out of a shared table's read path without another agent
	 * having to prove nothing else depends on the old behaviour first.
	 *
	 * @return array<int, array{id: int, payload: array, attempts: int, version_error: ?string}>
	 * @throws \LogicException When called with no transaction open
	 */
	public function ClaimUndelivered(string $eventType, int $limit = self::DRAIN_BATCH_SIZE): array
	{
		$db = DatabaseService::GetInstance();
		$pdo = $db->GetDbConnectionRaw();

		if (!$pdo->inTransaction())
		{
			throw new \LogicException('ClaimUndelivered requires an open transaction, so the claim it takes lasts as long as the caller needs it to');
		}

		// The lock clause is per-dialect (DatabaseDialect::GetRowClaimLockClause()):
		// PostgreSQL's `FOR UPDATE SKIP LOCKED` is not portable SQL - SQLite has no such
		// syntax at all, and this drain runs on both engines (run-tests.sh's mqtt phase
		// exercises the outbox on SQLite as well as PostgreSQL; see that comment for why).
		// The frozen SQLite comparison database predates migration 0326.
		$version = $db->GetDialect()->GetName() === 'pgsql' ? 'event_version' : 'NULL AS event_version';
		$query = $pdo->prepare(
			'SELECT id, payload, attempts, ' . $version . ' FROM outbox'
				. ' WHERE event_type = ? AND delivered_at IS NULL AND dead_lettered_at IS NULL'
				. ' ORDER BY id LIMIT ?' . $db->GetDialect()->GetRowClaimLockClause()
		);
		$query->execute([$eventType, $limit]);

		$rows = [];

		foreach ($query->fetchAll(\PDO::FETCH_ASSOC) as $row)
		{
			// Same corrupt-row handling as GetUndelivered(): a payload that is not a JSON
			// object becomes an empty array, so the caller's own validation decides what
			// happens to it rather than a TypeError taking the whole drain with it.
			$versionError = self::DescribeUnsupportedEventVersion($row['event_version']);
			$decoded = $versionError === null ? json_decode((string)$row['payload'], true) : null;

			$rows[] = [
				'id' => (int)$row['id'],
				'payload' => is_array($decoded) ? $decoded : [],
				'version_error' => $versionError,
				'attempts' => (int)$row['attempts']
			];
		}

		return $rows;
	}

	/**
	 * How many events of a type are still waiting, excluding dead-lettered ones.
	 *
	 * Deliberately allowed to throw. A caller that has to *prove* the queue is empty - the
	 * CLI drain, which exits 0 on the answer - must not be handed a zero that actually means
	 * "the database did not answer". BookingEventPublisher::HasBookings() is the swallowing
	 * counterpart, for the shutdown handler, which must not throw.
	 *
	 * @throws \Throwable Whatever the database raises
	 */
	public function CountUndelivered(string $eventType): int
	{
		return (int)$this->DB->outbox()->where('event_type = :1 AND delivered_at IS NULL AND dead_lettered_at IS NULL', $eventType)->count();
	}

	/**
	 * How many events of a type have been set aside as undeliverable.
	 *
	 * Reported by the CLI, because a drain that leaves rows behind should say so rather than
	 * exiting 0 on a queue that is empty only because the unreadable rows stopped counting.
	 */
	public function CountDeadLettered(string $eventType): int
	{
		return (int)$this->DB->outbox()->where('event_type = :1 AND dead_lettered_at IS NOT NULL', $eventType)->count();
	}

	/**
	 * Marks rows delivered. Called only after the consumer has confirmed it took them.
	 *
	 * @param int[] $ids
	 */
	public function MarkDelivered(array $ids): void
	{
		if (count($ids) === 0)
		{
			return;
		}

		$this->AsBookkeeping(function () use ($ids)
		{
			$now = Instant::Now();

			foreach ($ids as $id)
			{
				$row = $this->DB->outbox()->where('id = :1', (int)$id)->fetch();

				if ($row !== null)
				{
					$row->update(['delivered_at' => $now]);
				}
			}
		});
	}

	/**
	 * Records a failed delivery attempt against rows that stay in the queue.
	 *
	 * attempts and last_error are what make a permanently failing event visible rather than
	 * merely slow - without them a poison event is indistinguishable from an idle queue.
	 *
	 * @param int[] $ids
	 */
	public function RecordFailure(array $ids, string $error): void
	{
		if (count($ids) === 0)
		{
			return;
		}

		$this->AsBookkeeping(function () use ($ids, $error)
		{
			foreach ($ids as $id)
			{
				$row = $this->DB->outbox()->where('id = :1', (int)$id)->fetch();

				if ($row !== null)
				{
					$row->update([
						'attempts' => (int)$row['attempts'] + 1,
						// Bounded: a driver can return a very long message and this column is
						// for a human glancing at why a queue stopped moving
						'last_error' => substr($error, 0, 1000)
					]);
				}
			}
		});
	}

	/**
	 * Sets rows aside as undeliverable, recording why.
	 *
	 * Not a deletion and not an acknowledgement. The event still happened and the row is
	 * still the evidence of it; what has changed is that nothing will try to deliver it
	 * again, so it stops blocking the queue behind it. attempts is advanced too, so the row
	 * reads as something that was tried rather than something that was skipped.
	 *
	 * @param int[] $ids
	 */
	public function DeadLetter(array $ids, string $reason): void
	{
		if (count($ids) === 0)
		{
			return;
		}

		$this->AsBookkeeping(function () use ($ids, $reason)
		{
			$now = Instant::Now();

			foreach ($ids as $id)
			{
				$row = $this->DB->outbox()->where('id = :1', (int)$id)->fetch();

				if ($row !== null)
				{
					$row->update([
						'dead_lettered_at' => $now,
						'attempts' => (int)$row['attempts'] + 1,
						'last_error' => substr($reason, 0, 1000)
					]);
				}
			}
		});
	}

	/**
	 * Puts dead-lettered InfluxDB events back in the queue (issue #902).
	 *
	 * DeadLetter() is a one-way door on its own: a row set aside because the endpoint was
	 * misconfigured at the time (a bucket refusing one field while accepting another) would
	 * otherwise be lost to InfluxDB for good. This is the operator's way back, reached only
	 * through bin/victual-publish-state --requeue-dead - there is deliberately no route or page.
	 *
	 * **Only stock.transaction_booked rows.** Redelivering one is an overwrite: BuildLines()
	 * derives every line from the stored payload alone (event_id tag, payload timestamp), so
	 * the second write names the same points as the first. A label.print_requested row is
	 * not like that - the job may have printed - and labels recover through reprint, which
	 * makes a new job. Any other event type is refused rather than guessed at.
	 *
	 * **Atomic and re-checked.** With $execute, one transaction selects the candidates
	 * FOR UPDATE with the eligibility predicate applied again, and clears dead_lettered_at on
	 * exactly the rows it locked. A row delivered or requeued by someone else between an
	 * operator's dry run and this call is therefore not touched, and is reported. The lock is
	 * a plain FOR UPDATE and never GetRowClaimLockClause(): SKIP LOCKED would silently drop a
	 * row from an explicit id list.
	 *
	 * **Against a drain.** ClaimUndelivered() only claims rows with dead_lettered_at IS NULL, so
	 * it cannot hold a row this method clears. A row a drain is dead-lettering but has not
	 * committed still reads as not dead-lettered here, so it is neither selected nor waited
	 * for. Once this commits the row is an ordinary undelivered row and the next drain claims
	 * it once.
	 *
	 * **Preserved.** attempts and last_error are not touched: last_error is overwritten only by
	 * a later failure. The result carries each row's previous values, because printing them is
	 * the only record of why the row was set aside.
	 *
	 * Explicit ids are all-or-nothing: if any id is ineligible nothing is requeued, so a typo
	 * never half-applies. A selection by event type has no such list and requeues whatever is
	 * eligible, optionally refusing when the count is not the one the operator saw.
	 *
	 * @param int[] $ids Explicit row ids; empty selects every eligible row of the type
	 * @param bool $execute False reports what would be requeued and changes nothing
	 * @param int|null $expectedCount When set with $execute, refuse (changing nothing) unless exactly this many rows are eligible
	 * @return array{executed: bool, eligible: array<int, array{id: int, dead_lettered_at: string, attempts: int, last_error: ?string}>, requeued: int[], ineligible: array<int, string>, refusal: ?string}
	 * @throws \InvalidArgumentException For an event type other than stock.transaction_booked
	 */
	public function RequeueDeadLettered(array $ids, string $eventType, bool $execute, ?int $expectedCount = null): array
	{
		if ($eventType !== self::EVENT_STOCK_TRANSACTION_BOOKED)
		{
			throw new \InvalidArgumentException('Only ' . self::EVENT_STOCK_TRANSACTION_BOOKED . ' rows can be requeued; "' . $eventType . '" rows are not safe to redeliver (label jobs recover through reprint)');
		}

		$ids = array_values(array_unique(array_map('intval', $ids)));
		sort($ids);

		// Bookkeeping like the rest of this class: requeueing records what an operator did to
		// the queue, not what the household did, so it must not move the changed time. The
		// statements below are raw, which the change callback does not see anyway; the wrapper
		// keeps that true if one is ever moved onto LessQL.
		return DatabaseService::GetInstance()->RunAsBookkeeping(function () use ($ids, $eventType, $execute, $expectedCount)
		{
			$db = DatabaseService::GetInstance();

			if (!$execute)
			{
				return $this->PlanRequeue($db->GetDbConnectionRaw(), $ids, $eventType, false, '');
			}

			return $db->InTransaction(function () use ($db, $ids, $eventType, $expectedCount)
			{
				$pdo = $db->GetDbConnectionRaw();

				// SQLite has no row locks (and one writer at a time), so nothing is appended there
				$plan = $this->PlanRequeue($pdo, $ids, $eventType, true, $db->GetDialect()->GetName() === 'pgsql' ? ' FOR UPDATE' : '');

				if ($plan['refusal'] !== null || count($plan['ineligible']) > 0)
				{
					return $plan;
				}

				if ($expectedCount !== null && count($plan['eligible']) !== $expectedCount)
				{
					$plan['refusal'] = count($plan['eligible']) . ' row(s) are eligible now, not the ' . $expectedCount . ' expected; nothing was requeued';

					return $plan;
				}

				$locked = array_column($plan['eligible'], 'id');
				$requeued = [];

				foreach (array_chunk($locked, 500) as $chunk)
				{
					$update = $pdo->prepare(
						'UPDATE outbox SET dead_lettered_at = NULL WHERE id IN (' . self::Placeholders(count($chunk)) . ')'
							. ' AND dead_lettered_at IS NOT NULL AND delivered_at IS NULL AND event_type = ? RETURNING id'
					);
					$update->execute(array_merge($chunk, [$eventType]));

					foreach ($update->fetchAll(\PDO::FETCH_COLUMN) as $id)
					{
						$requeued[] = (int)$id;
					}
				}

				sort($requeued);

				// Cannot differ while the rows are locked. If it ever does, nothing is reported
				// as done that was not, and the transaction rolls back.
				if ($requeued !== $locked)
				{
					throw new \RuntimeException('The rows requeued are not the rows that were locked; rolled back');
				}

				$plan['requeued'] = $requeued;

				return $plan;
			});
		});
	}

	/**
	 * The selection half of RequeueDeadLettered(): which rows qualify, and why each other
	 * requested id does not. The qualifying rows are locked when $lockClause is not empty.
	 *
	 * @param int[] $ids
	 */
	private function PlanRequeue(\PDO $pdo, array $ids, string $eventType, bool $executing, string $lockClause): array
	{
		$plan = ['executed' => $executing, 'eligible' => [], 'requeued' => [], 'ineligible' => [], 'refusal' => null];

		// The eligibility predicate; the UPDATE repeats it
		$sql = 'SELECT id, dead_lettered_at, attempts, last_error FROM outbox'
			. ' WHERE event_type = ? AND dead_lettered_at IS NOT NULL AND delivered_at IS NULL';
		$params = [$eventType];

		if (count($ids) > 0)
		{
			$sql .= ' AND id IN (' . self::Placeholders(count($ids)) . ')';
			$params = array_merge($params, $ids);
		}

		// Ordered so that two requeues locking overlapping sets take the locks in one order
		$query = $pdo->prepare($sql . ' ORDER BY id' . $lockClause);
		$query->execute($params);

		foreach ($query->fetchAll(\PDO::FETCH_ASSOC) as $row)
		{
			$plan['eligible'][] = [
				'id' => (int)$row['id'],
				'dead_lettered_at' => (string)$row['dead_lettered_at'],
				'attempts' => (int)$row['attempts'],
				'last_error' => $row['last_error'] === null ? null : (string)$row['last_error']
			];
		}

		$missing = array_values(array_diff($ids, array_column($plan['eligible'], 'id')));

		if (count($missing) === 0)
		{
			return $plan;
		}

		$state = $pdo->prepare('SELECT id, event_type, delivered_at, dead_lettered_at FROM outbox WHERE id IN (' . self::Placeholders(count($missing)) . ')');
		$state->execute($missing);
		$rows = [];

		foreach ($state->fetchAll(\PDO::FETCH_ASSOC) as $row)
		{
			$rows[(int)$row['id']] = $row;
		}

		foreach ($missing as $id)
		{
			if (!isset($rows[$id]))
			{
				$plan['ineligible'][$id] = 'does not exist';
			}
			elseif ($rows[$id]['event_type'] !== $eventType)
			{
				$plan['ineligible'][$id] = 'is a ' . $rows[$id]['event_type'] . ' row, not an InfluxDB event'
					. ($rows[$id]['event_type'] === self::EVENT_LABEL_PRINT_REQUESTED ? ' (label jobs recover through reprint)' : '');
			}
			elseif ($rows[$id]['delivered_at'] !== null)
			{
				$plan['ineligible'][$id] = 'was already delivered at ' . $rows[$id]['delivered_at'];
			}
			elseif ($rows[$id]['dead_lettered_at'] === null)
			{
				$plan['ineligible'][$id] = 'is not dead-lettered';
			}
			else
			{
				$plan['ineligible'][$id] = 'changed state while it was being checked';
			}
		}

		return $plan;
	}

	private static function Placeholders(int $count): string
	{
		return implode(',', array_fill(0, $count, '?'));
	}

	/**
	 * Runs a write without letting it count as a data change.
	 *
	 * Draining is bookkeeping: it records what was delivered, not what the household did.
	 * Without this, acknowledging a delivery would mark the database changed, which would
	 * mark the request dirty, which is the condition that triggered the drain - so every
	 * drain would schedule another one.
	 *
	 * Suppression, not the read-write-restore idiom SessionService and ApiKeyService use for
	 * their last-used stamps. A drain runs at request end with no lock of its own and can be
	 * running while another request commits; restoring a snapshot of the changed time would
	 * then discard that request's newer value, and a client polling
	 * `GET /api/system/db-changed-time` would never learn of the committed change. See
	 * DatabaseService::RunAsBookkeeping().
	 */
	private function AsBookkeeping(callable $work): void
	{
		DatabaseService::GetInstance()->RunAsBookkeeping($work);
	}
}
