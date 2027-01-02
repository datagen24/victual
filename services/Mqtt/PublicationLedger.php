<?php

namespace Victual\Services\Mqtt;

use Victual\Services\Database\PublisherSession;
use Victual\Services\DatabaseService;

/**
 * What has been published to which retained topic, kept in the database.
 *
 * This exists because retraction needs memory. Question 2's Response requires that deleting
 * a product, deactivating it or clearing its opt-in flag sends an empty retained payload to
 * that product's discovery and state topics - and by the time that has happened, the row
 * that would have told us the entity ever existed is gone. Something has to have written it
 * down first.
 *
 * It is a table rather than process memory for the reason the constitution gives: anything
 * that keeps state between requests is a cold-start problem, and ADR-0007 allows process
 * memory only for pure caches whose loss costs a recomputation. Losing this would cost a
 * retraction that never happens and a stale entity on a wall forever, which is not a
 * recomputation.
 *
 * The payload hash is what makes publishing twice a no-op the second time: an entity whose
 * discovery and state payloads are byte-identical to what the ledger says was last published
 * is skipped entirely.
 *
 * PostgreSQL writes use the dedicated publisher. The SQLite branch is confined to
 * the differential harness and uses the same bookkeeping suppression as the outbox.
 */
final class PublicationLedger
{
	public function __construct(private readonly ?PublisherSession $Publisher)
	{
		if ($Publisher === null && DatabaseService::GetInstance()->GetDialect()->GetName() !== 'sqlite')
		{
			throw new \LogicException('Publication requires the publisher session');
		}
	}

	public function Transaction(callable $work): mixed
	{
		if ($this->Publisher !== null)
		{
			return $this->Publisher->Transaction($work);
		}

		return DatabaseService::GetInstance()->InTransaction($work);
	}

	/** @return array<string, string> Object ID to payload hash. */
	public function GetPublished(): array
	{
		$sql = 'SELECT object_id, payload_hash FROM mqtt_published_entities';
		$rows = $this->Publisher !== null
			? $this->Publisher->Rows($sql)
			: DatabaseService::GetInstance()->ExecuteDbQuery($sql)->fetchAll(\PDO::FETCH_ASSOC);

		return array_column($rows, 'payload_hash', 'object_id');
	}

	/**
	 * Keep the existing per-object commits. If a later write fails, an earlier send
	 * must remain discoverable for retraction even if its product has since opted out.
	 */
	public function Commit(array $record, array $forget): void
	{
		foreach ($record as $objectId => $hash)
		{
			$this->Transaction(fn() => $this->Write(
				'INSERT INTO mqtt_published_entities (object_id, payload_hash) VALUES (?, ?)
				ON CONFLICT (object_id) DO UPDATE SET payload_hash = EXCLUDED.payload_hash', [$objectId, $hash]));
		}

		foreach ($forget as $objectId)
		{
			$this->Transaction(fn() => $this->Write(
				'DELETE FROM mqtt_published_entities WHERE object_id = ?', [$objectId]));
		}
	}

	private function Write(string $sql, array $values): void
	{
		if ($this->Publisher !== null)
		{
			$this->Publisher->Rows($sql, $values);
			return;
		}

		$database = DatabaseService::GetInstance();
		$database->RunAsBookkeeping(fn() => $database->ExecuteDbStatement($sql, $values));
	}

	/** Each retracted flag gets a fresh READ COMMITTED transaction on the locked session. */
	public function DropFlags(array $productIds): void
	{
		foreach ($productIds as $productId)
		{
			if ($this->Publisher !== null)
			{
				$this->Publisher->Transaction(fn() => $this->Publisher->Rows(
					'SELECT public.mqtt_cleanup_orphaned_flag(?)', [$productId]));
			}
			else
			{
				DatabaseService::GetInstance()->ExecuteDbStatement('DELETE FROM mqtt_product_entities WHERE product_id = ?', [$productId]);
			}
		}
	}
}
