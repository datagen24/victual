<?php

namespace Victual\Services\Database\Schema;

/**
 * Brings the catalog's views, functions and triggers to what their files say (ADR-0060).
 *
 * Always called inside the release's transaction. It touches only what differs, so a run with
 * nothing to do reads the catalog and takes no lock that a reader or writer would wait for.
 */
class ManagedSchemaPass
{
	private \PDO $Pdo;
	private ManagedSchema $Schema;
	private RoleNames $Roles;
	private ImageKey $Image;
	private ConstraintTriggers $Triggers;

	/** @var callable(string, bool): void Called with a message and whether it is a security event */
	private $Report;

	/** @var array<string, array<int, array<string, mixed>>> */
	private array $Catalog = [];

	/** @var array<string, true> Objects this run dropped, to be created again when their turn comes */
	private array $Dropped = [];

	/** @var array<string, true> */
	private array $Applied = [];

	/** @var array<string, array{definition: string, readers?: string[], hash?: string}> Definitions and named view readers held across a temporary drop */
	private array $Held = [];

	public function __construct(\PDO $pdo, ManagedSchema $schema, RoleNames $roles, ImageKey $image, callable $report)
	{
		$this->Pdo = $pdo;
		$this->Schema = $schema;
		$this->Roles = $roles;
		$this->Image = $image;
		$this->Report = $report;
	}

	/**
	 * @param array<string, true> $dropped Objects the runner dropped ahead of a numbered migration
	 * @param bool $restated Whether this run replayed migrations from before the cut-over, which
	 *                       define objects themselves; what differs then is not an outside change
	 * @param bool $all Apply every object, whatever is recorded
	 * @return string[] Keys of the objects applied
	 */
	public function Run(array $dropped = [], bool $restated = false, bool $all = false): array
	{
		// If a batch rolls this pass back to its savepoint, the definitions held before its
		// numbered migrations are still needed, but none captured during the failed pass are.
		$heldBeforePass = $this->Held;
		try
		{
			$result = $this->ApplyObjects($dropped, $restated, $all);
			$this->Held = [];
			return $result;
		}
		catch (\Throwable $ex)
		{
			$this->Held = $heldBeforePass;
			throw $ex;
		}
	}

	private function ApplyObjects(array $dropped, bool $restated, bool $all): array
	{
		$this->Dropped = $dropped;
		$this->Applied = [];
		$this->Catalog = SchemaState::Catalog($this->Pdo);
		$recorded = SchemaState::Recorded($this->Pdo);
		$server = SchemaState::ServerMajor($this->Pdo);

		$pins = SchemaState::Pins($this->Pdo);
		$this->Triggers = new ConstraintTriggers($this->Pdo, $this->Schema, $this->Roles);
		$this->Triggers->Prepare($recorded, $pins, $this->Catalog);
		$removed = $this->RemoveTombstoned($recorded);

		foreach ($this->Schema->Objects() as $key => $object)
		{
			if ($object->Kind === ManagedObject::RECONCILER)
			{
				continue;
			}

			$record = $recorded[$key] ?? null;
			$sourceChanged = $record === null || $record['source_sha256'] !== $object->SourceHash($this->Roles);

			if (isset($pins[$key]))
			{
				// After a server upgrade the held definition is the same one, rendered anew.
				if ((int)$pins[$key]['server_major'] !== $server && $this->HashOf($key) !== null)
				{
					$pins[$key]['catalog_sha256'] = $this->HashOf($key);
					$this->Pdo->prepare('UPDATE schema_pins SET catalog_sha256 = ?, server_major = ? WHERE kind = ? AND name = ?')
						->execute([$this->HashOf($key), $server, $object->Kind, $object->Name]);
				}

				if (!$sourceChanged && isset($this->Held[$key]) && $this->RestoreHeld($object, $pins[$key], $record))
				{
					continue;
				}

				if (!$sourceChanged && !isset($this->Dropped[$key]) && $this->HashOf($key) === $pins[$key]['catalog_sha256'])
				{
					($this->Report)('pinned, left as it is: ' . $key . ' (' . $pins[$key]['reason'] . ')', false);
					continue;
				}

				$this->ClearPin($key, $sourceChanged ? 'this release changed its file' : 'the object no longer matches the pin');
			}

			$changed = $record !== null && $record['catalog_sha256'] !== $this->HashOf($key);

			if (!$all && !$sourceChanged && !$changed && !isset($this->Dropped[$key]))
			{
				continue;
			}

			// After a server upgrade a different hash says nothing about who changed what.
			if ($changed && !$restated && !$all && !isset($this->Dropped[$key]) && (int)$record['server_major'] === $server)
			{
				$this->RecordDrift($object, $record);
			}

			$this->Apply($object);
		}

		$this->Triggers->Verify();
		$reconciled = $this->Reconcile($recorded, $all);
		$this->Record($reconciled);
		$this->AssertNothingUnmanaged();
		$this->RecordImage($removed || $this->Applied !== [] || $reconciled !== []);

		return [...array_keys($this->Applied), ...$reconciled];
	}

	/**
	 * Drops the managed views that read any of $tables, directly or through another view, so that a
	 * numbered migration can change the tables (ADR-0060 decision 5). Null means every managed view.
	 *
	 * @param string[]|null $tables
	 * @return array<string, true> Keys of what was dropped, for Run()
	 */
	public function DropViewsOn(?array $tables): array
	{
		$this->Dropped = [];
		$this->Catalog = SchemaState::Catalog($this->Pdo);

		if ($tables === null)
		{
			$oids = [];

			foreach ($this->Catalog as $key => $entries)
			{
				if (str_starts_with($key, 'view:') && $this->Schema->Get($key) !== null)
				{
					$oids[] = $entries[0]['oid'];
				}
			}

			$this->DropViews($oids);
		}
		else
		{
			$find = $this->Pdo->prepare(<<<'SQL'
				SELECT DISTINCT r.ev_class::bigint
				FROM pg_depend d JOIN pg_rewrite r ON d.classid = 'pg_rewrite'::regclass AND d.objid = r.oid JOIN pg_class c ON c.oid = r.ev_class AND c.relkind = 'v'
				WHERE d.refclassid = 'pg_class'::regclass AND d.refobjid = to_regclass(?)
				SQL);

			foreach ($tables as $table)
			{
				$find->execute([$table]);
				$this->DropViews($find->fetchAll(\PDO::FETCH_COLUMN));
			}
		}

		return $this->Dropped;
	}

	/** The hash of the one object of this name; null when there is none or, for a function, more than one. */
	private function HashOf(string $key): ?string
	{
		$entries = $this->Catalog[$key] ?? [];

		return count($entries) === 1 ? $entries[0]['catalog_sha256'] : null;
	}

	private function Apply(ManagedObject $object): void
	{
		$statements = SqlText::Statements($this->Roles->Substitute($object->Text));

		if ($statements === [])
		{
			throw new SchemaReleaseException($object->Path . ' holds no statement');
		}

		try
		{
			match ($object->Kind)
			{
				ManagedObject::FUNCTION => $this->ApplyFunction($object, $statements),
				ManagedObject::VIEW => $this->ApplyView($object, $statements),
				ManagedObject::TRIGGER => $this->ApplyTrigger($object, $statements),
				default => $this->ExecuteAll($statements)
			};
		}
		catch (\PDOException $ex)
		{
			throw new ManagedObjectException($object, $ex);
		}

		unset($this->Dropped[$object->Key()]);
		$this->Applied[$object->Key()] = true;
	}

	private function ApplyTrigger(ManagedObject $object, array $statements): void
	{
		$key = $object->Key();
		if (!isset($this->Dropped[$key]) && $this->Triggers->RequiresReplacement($key))
		{
			$this->DropTrigger($key);
		}
		$this->ExecuteAll($statements);
	}

	private function DropTrigger(string $key): void
	{
		[$table, $name] = explode('/', substr($key, 8), 2);
		$table = $this->Qualified($table);
		$this->Triggers->BeforeDrop($key, $table);
		$this->Pdo->exec('DROP TRIGGER ' . RoleNames::Quote($name) . ' ON ' . $table . ' RESTRICT');
	}

	private function ApplyFunction(ManagedObject $object, array $statements): void
	{
		$key = $object->Key();
		$owner = $object->IsSecurityDefiner() ? $this->Roles->Get($object->OwnerPurpose) : $this->CurrentUser();
		$existing = $this->FunctionsNamed($object->Name);

		// CREATE OR REPLACE keeps the owner, and only the owner may run it. The migrating role owns
		// the schema, which lets it drop what somebody else owns in it, and nothing more.
		foreach ($existing as $oid => $currentOwner)
		{
			if ($currentOwner !== $owner)
			{
				$this->DropFunction($object, $oid);
				unset($existing[$oid]);
			}
		}

		$this->Pdo->exec('SET LOCAL check_function_bodies = off');
		$create = function () use ($object, $statements)
		{
			$this->AsOwner($object, function () use ($object, $statements)
			{
				$this->Pdo->exec($statements[0]);
				$this->ResetFunctionAccess($object);
				$this->ExecuteAll(array_slice($statements, 1));
			});
		};

		try
		{
			$this->InSavepoint($create);
		}
		catch (\PDOException $ex)
		{
			// invalid_function_definition: a changed return type or parameter name, which
			// CREATE OR REPLACE refuses.
			if (self::SqlState($ex) !== '42P13' || $existing === [])
			{
				throw $ex;
			}

			foreach (array_keys($existing) as $oid)
			{
				$this->DropFunction($object, $oid);
			}

			$existing = [];
			$create();
		}

		$this->Pdo->exec('RESET check_function_bodies');

		// New argument types make a second function rather than replacing the first.
		if (count($now = $this->FunctionsNamed($object->Name)) > 1)
		{
			foreach (array_keys($existing) as $oid)
			{
				$this->DropFunction($object, $oid);
			}

			if (count($now) - count($existing) !== 1)
			{
				throw new SchemaReleaseException($key . ' did not end up as one function; its file must define exactly one.');
			}
		}
	}

	/**
	 * Runs $work as the role that owns a SECURITY DEFINER function, or as the migrating role for a
	 * plain one. The owner role needs CREATE on the schema to create a function in it. It gets that
	 * here and loses it before the transaction can commit.
	 */
	private function AsOwner(ManagedObject $object, callable $work): void
	{
		if (!$object->IsSecurityDefiner())
		{
			$work();

			return;
		}

		$schema = RoleNames::Quote($this->SchemaOf($object->Name));
		$role = $this->Roles->Quoted($object->OwnerPurpose);
		$this->Pdo->exec('GRANT USAGE, CREATE ON SCHEMA ' . $schema . ' TO ' . $role);
		$this->Pdo->exec('SET LOCAL ROLE ' . $role);
		$work();
		$this->Pdo->exec('RESET ROLE');
		$this->Pdo->exec('REVOKE CREATE ON SCHEMA ' . $schema . ' FROM ' . $role);
	}

	/**
	 * Access starts from a known state on every application, because CREATE OR REPLACE keeps what was
	 * granted before: PUBLIC and everyone else lose EXECUTE. The application then gets it on a plain
	 * function, which runs with the caller's own privileges. On a SECURITY DEFINER function only the
	 * file's own GRANTs give it to anybody.
	 */
	private function ResetFunctionAccess(ManagedObject $object): void
	{
		foreach ($this->FunctionsNamed($object->Name) as $oid => $owner)
		{
			$signature = $this->Pdo->query('SELECT ' . (int)$oid . '::regprocedure::text')->fetchColumn();
			$this->ResetAccess('FUNCTION ' . $signature, "SELECT proacl AS acl, 'f' AS type, proowner AS owner FROM pg_proc WHERE oid = " . (int)$oid, $owner);

			if (!$object->IsSecurityDefiner())
			{
				$this->Pdo->exec('GRANT EXECUTE ON FUNCTION ' . $signature . ' TO ' . $this->Roles->Quoted('app'));
			}
		}
	}

	private function ApplyView(ManagedObject $object, array $statements): void
	{
		$name = $this->Qualified($object->Name);
		$current = $this->Pdo->prepare("SELECT oid::bigint AS oid, pg_get_userbyid(relowner) AS owner FROM pg_class WHERE oid = to_regclass(?) AND relkind = 'v'");
		$current->execute([$name]);
		$row = $current->fetch(\PDO::FETCH_ASSOC);

		if ($row !== false && $row['owner'] !== $this->CurrentUser())
		{
			$this->DropViews([$row['oid']]);
			$row = false;
		}

		try
		{
			$this->InSavepoint(fn () => $this->Pdo->exec($statements[0]));
		}
		catch (\PDOException $ex)
		{
			// invalid_table_definition: the output columns changed in a way CREATE OR REPLACE VIEW
			// refuses. The views on top of this one go too, and come back when their turn comes.
			if (self::SqlState($ex) !== '42P16' || $row === false)
			{
				throw $ex;
			}

			$this->DropViews([$row['oid']]);
			$this->Pdo->exec($statements[0]);
		}

		$this->GrantViewAccess($object);
		$this->ExecuteAll(array_slice($statements, 1));
	}

	/** What the migrating role's default privileges give the application on a table, and nothing else. */
	private function GrantViewAccess(ManagedObject $object): void
	{
		$name = $this->Qualified($object->Name);
		$this->ResetAccess('TABLE ' . $name, "SELECT relacl AS acl, 'r' AS type, relowner AS owner FROM pg_class WHERE oid = to_regclass(" . $this->Pdo->quote($name) . ')', $this->CurrentUser());
		$this->Pdo->exec('GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE ' . $name . ' TO ' . $this->Roles->Quoted('app'));
	}

	/** Leaves the owner with every privilege on an object and nobody else with any. */
	private function ResetAccess(string $object, string $aclQuery, string $owner): void
	{
		$grantees = $this->Pdo->query('SELECT DISTINCT CASE WHEN a.grantee = 0 THEN NULL ELSE pg_get_userbyid(a.grantee) END FROM (' . $aclQuery . ') AS o, aclexplode(coalesce(o.acl, acldefault(o.type::"char", o.owner))) AS a WHERE a.grantee <> o.owner')->fetchAll(\PDO::FETCH_COLUMN);

		foreach (array_unique([null, ...$grantees], SORT_REGULAR) as $grantee)
		{
			$this->Pdo->exec('REVOKE ALL ON ' . $object . ' FROM ' . ($grantee === null ? 'PUBLIC' : RoleNames::Quote($grantee)) . ' CASCADE');
		}

		$this->Pdo->exec('GRANT ALL ON ' . $object . ' TO ' . RoleNames::Quote($owner));
	}

	/**
	 * Drops one function with the views and triggers that use it, which come back when their turn
	 * comes. One that a table's own definition uses is never dropped.
	 */
	private function DropFunction(ManagedObject $object, int $oid): void
	{
		$dependents = $this->Pdo->query(<<<SQL
			SELECT CASE WHEN r.oid IS NOT NULL THEN 'view' WHEN t.oid IS NOT NULL THEN 'trigger' ELSE 'other' END AS kind,
				r.ev_class::bigint AS view_oid, t.tgname, c.relname, n.nspname, pg_describe_object(d.classid, d.objid, d.objsubid) AS description
			FROM pg_depend d
				LEFT JOIN pg_rewrite r ON d.classid = 'pg_rewrite'::regclass AND r.oid = d.objid
				LEFT JOIN pg_trigger t ON d.classid = 'pg_trigger'::regclass AND t.oid = d.objid
				LEFT JOIN pg_class c ON c.oid = t.tgrelid LEFT JOIN pg_namespace n ON n.oid = c.relnamespace
			WHERE d.refclassid = 'pg_proc'::regclass AND d.refobjid = $oid AND d.deptype <> 'i'
			SQL)->fetchAll(\PDO::FETCH_ASSOC);

		foreach ($dependents as $dependent)
		{
			if ($dependent['kind'] === 'other')
			{
				throw new SchemaReleaseException($object->Key() . ' cannot be replaced in place, and ' . $dependent['description'] . ' uses it. '
					. 'A numbered migration has to change a function that a table definition uses.');
			}
			if ($dependent['kind'] === 'trigger')
			{
				$key = 'trigger:' . $this->Unqualified($dependent['nspname'], $dependent['relname']) . '/' . $dependent['tgname'];
				if ($this->Triggers->HasRetainedPin($key)
					&& ($this->Schema->Get($object->Key()) === null || SchemaState::Recorded($this->Pdo)[$object->Key()]['source_sha256'] !== $object->SourceHash($this->Roles)))
				{
					throw new SchemaReleaseException($object->Key() . ' cannot be removed or recreated with a changed definition while ' . $key . ' is pinned.');
				}
			}
		}

		$this->DropViews(array_values(array_unique(array_column(array_filter($dependents, fn ($d) => $d['kind'] === 'view'), 'view_oid'))));

		foreach ($dependents as $dependent)
		{
			// A trigger on a dropped view went with it.
			if ($dependent['kind'] !== 'trigger' || isset($this->Dropped['trigger:' . $this->Unqualified($dependent['nspname'], $dependent['relname']) . '/' . $dependent['tgname']]))
			{
				continue;
			}

			$key = 'trigger:' . $this->Unqualified($dependent['nspname'], $dependent['relname']) . '/' . $dependent['tgname'];
			$this->AssertManaged($key);
			$this->Hold($key);
			$this->DropTrigger($key);
			$this->Dropped[$key] = true;
		}

		$this->Pdo->exec('DROP FUNCTION ' . $this->Pdo->query('SELECT ' . $oid . '::regprocedure::text')->fetchColumn());
	}

	/**
	 * Drops views and every view on top of them, the topmost first and never with CASCADE, so that
	 * nothing goes that has no file to come back from.
	 *
	 * @param array<int|string> $oids
	 */
	private function DropViews(array $oids): void
	{
		if ($oids === [])
		{
			return;
		}

		$find = $this->Pdo->prepare(<<<'SQL'
			WITH RECURSIVE dependents(oid, depth) AS (
				SELECT unnest(CAST(? AS oid[])), 0
				UNION
				SELECT r.ev_class, dependents.depth + 1
				FROM dependents
					JOIN pg_depend d ON d.refclassid = 'pg_class'::regclass AND d.refobjid = dependents.oid AND d.classid = 'pg_rewrite'::regclass
					JOIN pg_rewrite r ON r.oid = d.objid AND r.ev_class <> dependents.oid
			)
			SELECT n.nspname, c.relname, c.relkind, max(depth) AS depth,
				(SELECT json_agg(t.tgname) FROM pg_trigger t WHERE t.tgrelid = c.oid AND NOT t.tgisinternal) AS triggers
			FROM dependents JOIN pg_class c ON c.oid = dependents.oid JOIN pg_namespace n ON n.oid = c.relnamespace
			GROUP BY c.oid, n.nspname, c.relname, c.relkind
			ORDER BY max(depth) DESC, c.relname
			SQL);
		$find->execute(['{' . implode(',', array_map('intval', $oids)) . '}']);
		$views = $find->fetchAll(\PDO::FETCH_ASSOC);

		// Before the first drop, so that the message names what is in the way.
		foreach ($views as $view)
		{
			$this->AssertManaged(($view['relkind'] === 'v' ? 'view:' : 'materialized view:') . $this->Unqualified($view['nspname'], $view['relname']));
		}

		foreach ($views as $view)
		{
			$name = $this->Unqualified($view['nspname'], $view['relname']);
			$this->Hold('view:' . $name);

			foreach (json_decode($view['triggers'] ?? '[]', true) as $trigger)
			{
				$this->Hold('trigger:' . $name . '/' . $trigger);
			}

			$this->Pdo->exec('DROP VIEW ' . RoleNames::Quote($view['nspname']) . '.' . RoleNames::Quote($view['relname']));
			$this->Dropped['view:' . $name] = true;

			foreach (json_decode($view['triggers'] ?? '[]', true) as $trigger)
			{
				$this->Dropped['trigger:' . $name . '/' . $trigger] = true;
			}
		}
	}

	private function AssertManaged(string $key): void
	{
		if ($this->Schema->Get($key) === null && !isset($this->Schema->Tombstones()[$key]))
		{
			throw new SchemaReleaseException('The release has to replace an object that ' . $key . ' uses, and Victual does not manage ' . $key . '. '
				. 'Drop it, or move it to a schema of its own that reads no Victual view, and run the migration again.');
		}
	}

	/** @param array<string, array<string, mixed>> $recorded */
	private function RemoveTombstoned(array $recorded): bool
	{
		$gone = array_filter(array_keys($recorded), fn ($key) => $this->Schema->Get($key) === null);

		foreach ($gone as $key)
		{
			if (!isset($this->Schema->Tombstones()[$key]))
			{
				throw new SchemaReleaseException($key . ' was applied by an earlier release and has neither a file nor a line in db/pgsql/schema/removed.list. '
					. 'Nothing was dropped: restore the file, or add the line when the removal is meant.');
			}
		}

		// Triggers first, then views, then functions, so that nothing is dropped while in use.
		$order = [ManagedObject::TRIGGER => 0, ManagedObject::VIEW => 1, ManagedObject::FUNCTION => 2, ManagedObject::RECONCILER => 3];
		usort($gone, fn ($a, $b) => $order[strtok($a, ':')] <=> $order[strtok($b, ':')]);

		foreach ($gone as $key)
		{
			[$kind, $name] = explode(':', $key, 2);

			foreach ($this->Catalog[$key] ?? [] as $entry)
			{
				if ($kind === ManagedObject::TRIGGER)
				{
					$this->DropTrigger($key);
				}
				elseif ($kind === ManagedObject::VIEW)
				{
					$this->DropViews([$entry['oid']]);
				}
				elseif ($kind === ManagedObject::FUNCTION)
				{
					$this->DropFunction(new ManagedObject($kind, $name, '', ''), (int)$entry['oid']);
				}
			}

			$this->Pdo->prepare('DELETE FROM schema_objects WHERE kind = ? AND name = ?')->execute([$kind, $name]);
			$this->Pdo->prepare('DELETE FROM schema_pins WHERE kind = ? AND name = ?')->execute([$kind, $name]);
			unset($this->Dropped[$key], $this->Catalog[$key]);
			($this->Report)('removed: ' . $key . ' (' . $this->Schema->Tombstones()[$key] . ')', false);
		}

		return $gone !== [];
	}

	private function RecordDrift(ManagedObject $object, array $record): void
	{
		$entries = $this->Catalog[$object->Key()] ?? [];
		$found = count($entries) === 1 ? $entries[0] : null;
		$access = $found !== null && $found['access_sha256'] !== $record['access_sha256'];
		$security = $access || $object->IsSecurityDefiner() || in_array(true, array_column($entries, 'definer'), true);
		$what = match (true)
		{
			$entries === [] => 'it was dropped',
			$found === null => 'a second function of the same name was added',
			$access => 'its owner or privileges changed (now owned by ' . ($found['owner'] ?? 'nobody') . '; ' . $found['access'] . ')',
			default => 'its definition changed'
		};

		$this->Pdo->prepare('INSERT INTO schema_drift (kind, name, recorded_sha256, found_sha256, security, detail, reverted_by_version) VALUES (?, ?, ?, ?, ?, ?, ?)')
			->execute([$object->Kind, $object->Name, $record['catalog_sha256'], $found['catalog_sha256'] ?? null, $security ? 't' : 'f', $what, $this->Image->Version]);
		($this->Report)('changed outside the migration runner and put back: ' . $object->Key() . ' - ' . $what, $security);
	}

	/**
	 * Brings back a pinned object that had to make way for this release, as the operator left it.
	 * False when the held definition no longer fits the tables; its file is applied then.
	 */
	private function RestoreHeld(ManagedObject $object, array $pin, array $record): bool
	{
		$key = $object->Key();

		try
		{
			$this->InSavepoint(function () use ($object, $key, $record)
			{
				$held = $this->Held[$key];
				$this->Pdo->exec($held['definition']);

				if ($object->Kind === ManagedObject::VIEW)
				{
					$this->GrantViewAccess($object);
					if ($held['readers'] !== [])
					{
						// A major upgrade can change the catalog rendering. Require an exact
						// match before and after the drop, regardless of the recorded major.
						$readers = implode(', ', array_map([RoleNames::class, 'Quote'], $held['readers']));
						$this->Pdo->exec('GRANT SELECT ON TABLE ' . $this->Qualified($object->Name) . ' TO ' . $readers);
						if ($held['hash'] !== $record['catalog_sha256']
							|| SchemaState::Catalog($this->Pdo)[$key][0]['catalog_sha256'] !== $held['hash'])
						{
							throw new SchemaReleaseException('Cannot verify named readers of pinned ' . $key
								. '. Review the view and its grants before unpinning it and retrying the release.');
						}
					}
				}
			});
		}
		catch (\PDOException $ex)
		{
			if ($this->Triggers->HasRetainedPin($key))
			{
				throw new SchemaReleaseException('Cannot restore the retained pin for ' . $key, 0, $ex);
			}
			return false;
		}

		unset($this->Dropped[$key], $this->Held[$key]);
		$this->Catalog[$key] = SchemaState::Catalog($this->Pdo)[$key];
		$this->Pdo->prepare('UPDATE schema_pins SET catalog_sha256 = ? WHERE kind = ? AND name = ?')->execute([$this->HashOf($key), $object->Kind, $object->Name]);
		($this->Report)('pinned, put back as it was: ' . $key . ' (' . $pin['reason'] . ')', false);

		return true;
	}

	/** Remembers a pinned object's present definition before it is dropped. */
	private function Hold(string $key): void
	{
		$pin = SchemaState::Exists($this->Pdo) ? (SchemaState::Pins($this->Pdo)[$key] ?? null) : null;
		if ($pin === null)
		{
			return;
		}

		// Run clears a stale pin and applies its file. Hashes from different server majors cannot be compared.
		if ((int)$pin['server_major'] === SchemaState::ServerMajor($this->Pdo) && $this->HashOf($key) !== $pin['catalog_sha256'])
		{
			return;
		}

		$oid = (int)$this->Catalog[$key][0]['oid'];
		if (!str_starts_with($key, 'view:'))
		{
			$this->Held[$key] = ['definition' => $this->Pdo->query(<<<SQL
				SELECT pg_get_triggerdef(t.oid) || ';' ||
					-- CREATE already enables the trigger. ALTER TABLE cannot change a view trigger.
					CASE WHEN t.tgenabled = 'O' THEN '' ELSE format('ALTER TABLE %s %s TRIGGER %I;', t.tgrelid::regclass,
						CASE t.tgenabled WHEN 'A' THEN 'ENABLE ALWAYS' WHEN 'R' THEN 'ENABLE REPLICA' ELSE 'DISABLE' END, t.tgname) END
					|| format('COMMENT ON TRIGGER %I ON %s IS %L', t.tgname, t.tgrelid::regclass, obj_description(t.oid, 'pg_trigger'))
				FROM pg_trigger t WHERE t.oid = $oid
				SQL)->fetchColumn()];
			return;
		}

		// pg_get_viewdef gives only the query. Keep the options in the order the catalog hash uses.
		$definition = $this->Pdo->prepare(<<<'SQL'
			SELECT coalesce(' WITH (' || (
				SELECT string_agg(format('%I = %L', option_name, option_value), ', ' ORDER BY ordinality)
				FROM pg_options_to_table(c.reloptions) WITH ORDINALITY
			) || ')', '') || ' AS ' || pg_get_viewdef(c.oid)
			FROM pg_class c WHERE c.oid = ?
			SQL);
		$definition->execute([$oid]);
		$readers = $this->Pdo->prepare("SELECT DISTINCT r.rolname FROM pg_class c, aclexplode(c.relacl) a
			JOIN pg_roles r ON r.oid = a.grantee WHERE c.oid = ? AND r.oid <> c.relowner AND r.rolname <> ?
			AND a.privilege_type = 'SELECT' AND NOT a.is_grantable");
		$readers->execute([$oid, $this->Roles->Get('app')]);
		$this->Held[$key] = [
			'definition' => 'CREATE VIEW ' . $this->Qualified(substr($key, 5)) . $definition->fetchColumn(),
			'hash' => $this->Catalog[$key][0]['catalog_sha256'],
			'readers' => array_intersect($readers->fetchAll(\PDO::FETCH_COLUMN), $this->Roles->All())
		];
	}

	private function ClearPin(string $key, string $why): void
	{
		$this->Pdo->prepare('DELETE FROM schema_pins WHERE kind = ? AND name = ?')->execute(explode(':', $key, 2));
		($this->Report)('pin cleared: ' . $key . ' - ' . $why, false);
	}

	/**
	 * Rebuilds the stored state whose definition this run changed.
	 *
	 * @param array<string, array<string, mixed>> $recorded
	 * @return string[]
	 */
	private function Reconcile(array $recorded, bool $all): array
	{
		$ran = [];

		foreach ($this->Schema->Objects(ManagedObject::RECONCILER) as $key => $object)
		{
			$changed = ($recorded[$key]['source_sha256'] ?? null) !== $object->SourceHash($this->Roles);

			if ($all || $changed || array_intersect_key($this->Schema->DependencyClosure($object), $this->Applied + array_flip($ran)) !== [])
			{
				try
				{
					$this->ExecuteAll(SqlText::Statements($this->Roles->Substitute($object->Text)));
				}
				catch (\PDOException $ex)
				{
					throw new ManagedObjectException($object, $ex);
				}

				$ran[] = $key;
			}
		}

		return $ran;
	}

	/** @param string[] $reconciled */
	private function Record(array $reconciled): void
	{
		if ($this->Applied === [] && $reconciled === [])
		{
			return;
		}

		$this->Catalog = SchemaState::Catalog($this->Pdo);
		$server = SchemaState::ServerMajor($this->Pdo);
		$write = $this->Pdo->prepare(<<<'SQL'
			INSERT INTO schema_objects (kind, name, file_sha256, source_sha256, catalog_sha256, access_sha256, server_major, applied_at, applied_by_version, applied_by_revision, applied_by_commit_time)
			VALUES (?, ?, ?, ?, ?, ?, ?, now(), ?, ?, to_timestamp(?))
			ON CONFLICT (kind, name) DO UPDATE SET file_sha256 = EXCLUDED.file_sha256, source_sha256 = EXCLUDED.source_sha256, catalog_sha256 = EXCLUDED.catalog_sha256,
				access_sha256 = EXCLUDED.access_sha256, server_major = EXCLUDED.server_major, applied_at = EXCLUDED.applied_at, applied_by_version = EXCLUDED.applied_by_version,
				applied_by_revision = EXCLUDED.applied_by_revision, applied_by_commit_time = EXCLUDED.applied_by_commit_time
			SQL);

		foreach ([...array_keys($this->Applied), ...$reconciled] as $key)
		{
			$object = $this->Schema->Get($key);
			$entry = null;

			if ($object->Kind !== ManagedObject::RECONCILER)
			{
				$entries = $this->Catalog[$key] ?? [];

				if (count($entries) !== 1)
				{
					throw new SchemaReleaseException($object->Path . ' ran and left ' . count($entries) . ' objects named ' . $key . '. A file defines the one object it is named after.');
				}

				$entry = $entries[0];

				if ($entry['definer'] !== $object->IsSecurityDefiner())
				{
					throw new SchemaReleaseException($key . ($entry['definer'] ? ' is SECURITY DEFINER and its file has no "-- @owner:" header.' : ' has an "-- @owner:" header and is not SECURITY DEFINER.'));
				}
			}

			$write->execute([$object->Kind, $object->Name, $object->FileHash(), $object->SourceHash($this->Roles), $entry['catalog_sha256'] ?? '', $entry['access_sha256'] ?? '',
				$server, $this->Image->Version, $this->Image->Revision, $this->Image->CommitTime]);
		}
	}

	/** The application's schema holds nothing of these kinds that has no file (ADR-0060 decision 9). */
	private function AssertNothingUnmanaged(): void
	{
		$unmanaged = array_filter(array_keys($this->Catalog), fn ($key) => $this->Schema->Get($key) === null);

		if ($unmanaged !== [])
		{
			throw new SchemaReleaseException('The database holds objects that no file under db/pgsql/schema/ defines: ' . implode(', ', $unmanaged) . '. '
				. 'Move your own views, functions and triggers to a schema of their own, or drop them, and run the migration again.');
		}
	}

	/** The image key moves forward with every image that runs, so that an older one is recognised even when the newer changed no file. */
	private function RecordImage(bool $changed): void
	{
		$recorded = SchemaState::RecordedImage($this->Pdo);

		if ($recorded !== null && !$changed && ($this->Image->Compare($recorded) ?? 0) <= 0)
		{
			return;
		}

		$this->Pdo->prepare('INSERT INTO schema_image (only_row, version, revision, commit_time, recorded_at) VALUES (true, ?, ?, to_timestamp(?), now()) '
			. 'ON CONFLICT (only_row) DO UPDATE SET version = EXCLUDED.version, revision = EXCLUDED.revision, commit_time = EXCLUDED.commit_time, recorded_at = EXCLUDED.recorded_at')
			->execute([$this->Image->Version, $this->Image->Revision, $this->Image->CommitTime]);
	}

	/** @return array<int, string> oid => owner */
	private function FunctionsNamed(string $name): array
	{
		$find = $this->Pdo->prepare('SELECT p.oid::bigint, pg_get_userbyid(p.proowner) FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace WHERE n.nspname = ? AND p.proname = ? ORDER BY 1');
		$find->execute([$this->SchemaOf($name), $this->BareName($name)]);

		return $find->fetchAll(\PDO::FETCH_KEY_PAIR);
	}

	private ?string $OwnSchema = null;

	private function OwnSchema(): string
	{
		return $this->OwnSchema ??= $this->Pdo->query('SELECT current_schema()')->fetchColumn();
	}

	private function SchemaOf(string $name): string
	{
		return str_contains($name, '.') ? strstr($name, '.', true) : $this->OwnSchema();
	}

	private function BareName(string $name): string
	{
		return str_contains($name, '.') ? substr(strstr($name, '.'), 1) : $name;
	}

	private function Qualified(string $name): string
	{
		return RoleNames::Quote($this->SchemaOf($name)) . '.' . RoleNames::Quote($this->BareName($name));
	}

	private function Unqualified(string $schema, string $name): string
	{
		return $schema === $this->OwnSchema() ? $name : $schema . '.' . $name;
	}

	private function CurrentUser(): string
	{
		return $this->Pdo->query('SELECT current_user')->fetchColumn();
	}

	/** @param string[] $statements */
	private function ExecuteAll(array $statements): void
	{
		foreach ($statements as $statement)
		{
			$this->Pdo->exec($statement);
		}
	}

	private function InSavepoint(callable $work): void
	{
		$this->Pdo->exec('SAVEPOINT victual_managed_object');

		try
		{
			$work();
		}
		catch (\Throwable $ex)
		{
			$this->Pdo->exec('ROLLBACK TO SAVEPOINT victual_managed_object');
			$this->Pdo->exec('RELEASE SAVEPOINT victual_managed_object');

			throw $ex;
		}

		$this->Pdo->exec('RELEASE SAVEPOINT victual_managed_object');
	}

	public static function SqlState(\Throwable $ex): string
	{
		return $ex instanceof \PDOException ? (string)($ex->errorInfo[0] ?? $ex->getCode()) : '';
	}
}
