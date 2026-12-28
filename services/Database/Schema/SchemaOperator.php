<?php

namespace Victual\Services\Database\Schema;

use Victual\Services\DatabaseService;

/** What an operator can ask about the managed schema, and hold in place (ADR-0060 decision 3). */
class SchemaOperator
{
	private \PDO $Pdo;

	public function __construct(private DatabaseService $Database)
	{
		$this->Pdo = $Database->GetDbConnectionRaw();

		if (!SchemaState::Exists($this->Pdo))
		{
			throw new SchemaReleaseException('This database has no managed schema yet. Run bin/victual-migrate first.');
		}
	}

	/** Records the object as it is now, so that the migration runner leaves it alone. */
	public function Pin(string $key, string $reason): void
	{
		if (trim($reason) === '')
		{
			throw new SchemaReleaseException('A pin needs a reason, which the status report shows until the pin ends.');
		}

		$this->Database->GetDialect()->WithMigrationLock(function () use ($key, $reason)
		{
			$object = ManagedSchema::Load()->Get($key);
			$entries = SchemaState::Catalog($this->Pdo)[$key] ?? [];

			if ($object === null || $object->Kind === ManagedObject::RECONCILER || count($entries) !== 1)
			{
				throw new SchemaReleaseException($key . ' is not a managed object of this database. Write it as function:<name>, view:<name> or trigger:<table>/<name>.');
			}

			$this->AssertSafeToPin($key, $object, $entries[0]);

			[$kind, $name] = explode(':', $key, 2);
			$this->Pdo->prepare('INSERT INTO schema_pins (kind, name, catalog_sha256, server_major, reason) VALUES (?, ?, ?, ?, ?) '
				. 'ON CONFLICT (kind, name) DO UPDATE SET catalog_sha256 = EXCLUDED.catalog_sha256, server_major = EXCLUDED.server_major, reason = EXCLUDED.reason, pinned_by = session_user, pinned_at = CURRENT_TIMESTAMP')
				->execute([$kind, $name, $entries[0]['catalog_sha256'], SchemaState::ServerMajor($this->Pdo), $reason]);
		});
	}

	public function Unpin(string $key): void
	{
		$delete = $this->Pdo->prepare('DELETE FROM schema_pins WHERE kind = ? AND name = ?');
		$delete->execute(array_pad(explode(':', $key, 2), 2, ''));

		if ($delete->rowCount() === 0)
		{
			throw new SchemaReleaseException($key . ' is not pinned.');
		}
	}

	public function Status(): string
	{
		$out = 'Managed objects: ' . $this->Pdo->query('SELECT count(*) FROM schema_objects')->fetchColumn() . PHP_EOL;
		$image = SchemaState::RecordedImage($this->Pdo);
		$out .= 'Applied by: ' . ($image ?? 'no build yet') . PHP_EOL;
		$out .= 'This build: ' . ImageKey::OfThisImage() . PHP_EOL;
		$out .= 'Files match: ' . (SchemaState::Digest($this->Pdo) === ManagedSchema::Load()->Digest() ? 'yes' : 'NO - the application answers 503 until bin/victual-migrate has run') . PHP_EOL;

		$marker = ReleaseMarker::Read($this->Pdo);
		$out .= 'Release in progress: ' . ($marker === null ? 'no' : 'YES - ' . $marker['version'] . ', started ' . $marker['started_at'] . '. Run bin/victual-migrate to finish it') . PHP_EOL;

		$pins = SchemaState::Pins($this->Pdo);
		$out .= PHP_EOL . 'Pinned objects: ' . (count($pins) ?: 'none') . PHP_EOL;

		foreach ($pins as $key => $pin)
		{
			$out .= '  ' . $key . ' - ' . $pin['reason'] . ' (' . $pin['pinned_by'] . ', ' . $pin['pinned_at'] . ')' . PHP_EOL;
		}

		$drift = $this->Pdo->query('SELECT * FROM schema_drift ORDER BY id DESC LIMIT 20')->fetchAll(\PDO::FETCH_ASSOC);
		$out .= PHP_EOL . 'Changes made outside the migration runner and put back (latest 20): ' . ($drift === [] ? 'none' : '') . PHP_EOL;

		foreach ($drift as $row)
		{
			$out .= '  ' . $row['detected_at'] . ' ' . ($row['security'] ? '[security] ' : '') . $row['kind'] . ':' . $row['name'] . ' - ' . $row['detail'] . PHP_EOL;
		}

		return $out;
	}

	/** A pin holds a fix in place. It does not hold a function open that everybody can run as its owner. */
	private function AssertSafeToPin(string $key, ManagedObject $object, array $entry): void
	{
		if (!$entry['definer'] && !$object->IsSecurityDefiner())
		{
			return;
		}

		$safe = $this->Pdo->query("SELECT p.prosecdef AND coalesce((SELECT bool_or(setting ~ '^search_path=(.*, *)?\"?pg_temp\"?$') FROM unnest(p.proconfig) AS setting), false)
				AND NOT EXISTS (SELECT 1 FROM aclexplode(coalesce(p.proacl, acldefault('f', p.proowner))) AS a WHERE a.grantee = 0)
			FROM pg_proc p WHERE p.oid = " . (int)$entry['oid'])->fetchColumn();
		$owner = $object->IsSecurityDefiner() ? RoleNames::FromConfiguration()->Get($object->OwnerPurpose) : null;

		if ($safe !== true || $entry['owner'] !== $owner)
		{
			throw new SchemaReleaseException($key . ' cannot be pinned: a SECURITY DEFINER function has to belong to its owner role, set a search_path that ends in pg_temp, and be closed to PUBLIC.');
		}
	}
}
