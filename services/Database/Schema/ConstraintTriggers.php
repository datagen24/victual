<?php

namespace Victual\Services\Database\Schema;

/** Catalog checks for the ordinary and deferrable paths of ADR-0072. Lives for one managed pass. */
class ConstraintTriggers
{
	/** @var array<string, bool> Trigger key => whether the incoming file declares a constraint. */
	private array $Protected = [];
	private array $Tables = [];
	private array $OldGroups = [];
	private array $OldMembers = [];
	private array $OriginalOids = [];
	private array $UnknownPredecessors = [];
	private array $RetainedPins = [];

	public function __construct(private \PDO $Pdo, private ManagedSchema $Schema, private RoleNames $Roles)
	{
	}

	public function Prepare(array $recorded, array $pins, array $catalog): void
	{
		foreach ($this->Schema->Objects(ManagedObject::TRIGGER) as $key => $object)
		{
			if ($object->IsConstraintTrigger())
			{
				$this->Protected[$key] = true;
			}
		}

		// Include constraints replaced by ordinary triggers and those a tombstone removes.
		$installed = $this->Pdo->query(<<<'SQL'
			SELECT 'trigger:' || CASE WHEN n.nspname = current_schema() THEN '' ELSE n.nspname || '.' END || c.relname || '/' || t.tgname
			FROM pg_trigger t JOIN pg_class c ON c.oid = t.tgrelid JOIN pg_namespace n ON n.oid = c.relnamespace
			WHERE n.nspname IN (current_schema(), 'victual_auth') AND t.tgconstraint <> 0 AND NOT t.tgisinternal
				AND NOT EXISTS (SELECT FROM pg_depend d WHERE d.classid = 'pg_trigger'::regclass AND d.objid = t.oid AND d.deptype = 'e')
			SQL)->fetchAll(\PDO::FETCH_COLUMN);
		foreach ($installed as $key)
		{
			$this->Protected[$key] ??= false;
		}

		foreach ($this->Protected as $key => $incoming)
		{
			[$table, $name] = explode('/', substr($key, 8), 2);
			$this->Tables[$table] = true;
			$this->OriginalOids[$key] = $this->Inspect($table, $name, $key, $incoming, isset($recorded[$key]));
		}
		// Records hold hashes, not the former definition. If a changed or retired file
		// has drifted too, it could have been the missing half of a pair.
		foreach ($recorded as $key => $record)
		{
			if ($record['kind'] !== ManagedObject::TRIGGER || isset($this->Protected[$key])
				|| ($catalog[$key][0]['catalog_sha256'] ?? null) === $record['catalog_sha256']
				|| $this->Schema->Get($key)?->SourceHash($this->Roles) === $record['source_sha256'])
			{
				continue;
			}
			[$table] = explode('/', $record['name'], 2);
			$this->Tables[$table] = true;
			$this->UnknownPredecessors[$table] = $key;
		}

		$groups = $this->Groups();
		foreach ($groups as $group => $members)
		{
			if (array_intersect_key(array_filter($members, fn ($row) => $row['is_constraint']), $this->Protected))
			{
				$this->OldGroups[$group] = true;
				$this->OldMembers += $members;
			}
		}

		$pins = array_filter($pins, fn ($pin) => $pin['kind'] === ManagedObject::TRIGGER && isset($this->Tables[explode('/', $pin['name'], 2)[0]]));
		if ($pins !== [])
		{
			$this->CheckPins($groups, $recorded, $pins, $catalog);
		}
	}

	private function CheckPins(array $groups, array $recorded, array $pins, array $catalog): void
	{
		$declared = [];
		$protectedGroups = $this->OldGroups;
		foreach ($this->Schema->Objects(ManagedObject::TRIGGER) as $key => $source)
		{
			[$table] = explode('/', $source->Name, 2);
			if (!isset($this->Tables[$table]))
			{
				continue;
			}
			// PostgreSQL resolves unqualified and quoted function names as it will at CREATE.
			$create = SqlText::Skeleton(SqlText::Statements($source->Text)[0]);
			$ident = '(?:"(?:[^"]|"")+"|[a-z_][\w$]*)';
			if (preg_match('/\bEXECUTE\s+(?:FUNCTION|PROCEDURE)\s+(' . $ident . '(?:\s*\.\s*' . $ident . ')?)\s*\([^()]*\)\s*$/i', $create, $match) !== 1)
			{
				throw new SchemaReleaseException('Cannot identify the trigger function in ' . $key . ' while checking a pin.');
			}
			$query = $this->Pdo->prepare('SELECT to_regprocedure(?)::text');
			$query->execute([$match[1] . '()']);
			$group = $table . '/' . ($query->fetchColumn() ?: $match[1] . '()');
			$declared[$key] = $group;
			if ($source->IsConstraintTrigger())
			{
				$protectedGroups[$group] = true;
			}
		}
		foreach ($pins as $key => $pin)
		{
			[$table] = explode('/', substr($key, 8), 2);
			$source = $this->Schema->Get($key);
			if (!isset($this->Tables[$table], $recorded[$key]) || $source === null
				|| $recorded[$key]['source_sha256'] !== $source->SourceHash($this->Roles))
			{
				continue;
			}
			$live = $catalog[$key][0]['catalog_sha256'] ?? null;
			if ($live === null
				|| ((int)$pin['server_major'] === SchemaState::ServerMajor($this->Pdo) && $pin['catalog_sha256'] !== $live))
			{
				continue;
			}

			foreach ($groups as $group => $members)
			{
				if (!isset($members[$key]))
				{
					continue;
				}
				if (!isset($protectedGroups[$group]) && !isset($protectedGroups[$declared[$key]]))
				{
					continue 2;
				}
				$this->RetainedPins[$key] = true;
				// A lone unconditional constraint can keep an operator's firing mode. For a
				// split path, a changed pin must still agree with every retained member.
				if ($declared[$key] === $group && count(array_keys($declared, $group, true)) === count($members)
					&& $source->IsConstraintTrigger() === $members[$key]['is_constraint']
					&& self::SafeGroup($members) && $this->AllMembersRetained($members, $group, $declared, $recorded, $pins, $catalog))
				{
					continue 2;
				}
			}
			throw new SchemaReleaseException($key . ' has a retained pin whose firing condition cannot be verified for the changed trigger set. Unpin it or ship its fix.');
		}
	}

	private function AllMembersRetained(array $members, string $group, array $declared, array $recorded, array $pins, array $catalog): bool
	{
		foreach ($members as $key => $row)
		{
			$live = $catalog[$key][0]['catalog_sha256'] ?? null;
			if (($declared[$key] ?? null) !== $group || !isset($recorded[$key])
				|| $recorded[$key]['source_sha256'] !== $this->Schema->Get($key)->SourceHash($this->Roles)
				|| ($live !== $recorded[$key]['catalog_sha256'] && $live !== ($pins[$key]['catalog_sha256'] ?? null)))
			{
				return false;
			}
		}
		return true;
	}

	/** Lock the table and verify the catalog identity again immediately before a destructive drop. */
	public function BeforeDrop(string $key, string $qualifiedTable): void
	{
		if (!array_key_exists($key, $this->Protected))
		{
			return;
		}
		[$table, $name] = explode('/', substr($key, 8), 2);
		$this->Pdo->exec('LOCK TABLE ' . $qualifiedTable . ' IN ACCESS EXCLUSIVE MODE');
		$oid = $this->Inspect($table, $name, $key, $this->Protected[$key], true);
		if ($oid === null || $this->OriginalOids[$key] !== $oid)
		{
			throw new SchemaReleaseException($key . ' changed while the runner prepared its replacement.');
		}
	}

	public function RequiresReplacement(string $key): bool
	{
		return isset($this->OriginalOids[$key]);
	}

	public function HasRetainedPin(string $key): bool
	{
		return isset($this->RetainedPins[$key]);
	}

	/** Returns the live trigger OID, or null when it has yet to be installed. */
	private function Inspect(string $table, string $name, string $key, bool $incoming, bool $recorded, bool $verify = false): ?int
	{
		$query = $this->Pdo->prepare(<<<'SQL'
			SELECT c.relkind, c.relispartition, c.relowner = current_user::regrole AS owned, t.oid::bigint, t.tgisinternal, t.tgconstraint <> 0 AS is_constraint,
				EXISTS (SELECT FROM pg_depend d WHERE d.classid = 'pg_trigger'::regclass AND d.objid = t.oid AND d.deptype = 'e') AS extension_owned,
				EXISTS (SELECT FROM pg_constraint k WHERE k.connamespace = c.relnamespace AND k.conname = ?
					AND k.oid <> coalesce(t.tgconstraint, 0)) AS collision
			FROM pg_class c LEFT JOIN pg_trigger t ON t.tgrelid = c.oid AND t.tgname = ?
			WHERE c.oid = to_regclass(?)
			SQL);
		$query->execute([$name, $name, $this->Qualified($table)]);
		$row = $query->fetch(\PDO::FETCH_ASSOC);
		if ($row === false)
		{
			return null; // A later migration in this batch may create the table.
		}
		if (!$row['owned'] || $row['relkind'] !== 'r' || $row['relispartition'] || $row['tgisinternal'] || $row['extension_owned'] || ($row['oid'] !== null && !$recorded))
		{
			throw new SchemaReleaseException($key . ' must be a recorded, non-internal trigger on an ordinary table owned by the migrating role.');
		}
		if ($incoming && $row['collision'])
		{
			throw new SchemaReleaseException($key . ' shares its name with another constraint in the same schema.');
		}
		if ($verify && !$row['is_constraint'])
		{
			throw new SchemaReleaseException($key . ' did not install its constraint trigger.');
		}

		return $row['oid'] === null ? null : (int)$row['oid'];
	}

	/** Verify the effective definitions after installing files, restoring pins and applying tombstones. */
	public function Verify(): void
	{
		foreach ($this->Groups() as $group => $members)
		{
			[$table] = explode('/', $group, 2);
			$inserts = array_filter($members, fn ($row) => $row['fires_on_insert']);
			if (isset($this->UnknownPredecessors[$table]) && $inserts !== [] && !self::SafeGroup($inserts))
			{
				throw new SchemaReleaseException($this->UnknownPredecessors[$table] . ' no longer matched the recorded trigger. Cannot verify the remaining insert triggers: ' . implode(', ', array_keys($members)));
			}
			if ((isset($this->OldGroups[$group]) || array_intersect_key($members, $this->OldMembers)
				|| array_intersect_key(array_filter($members, fn ($row) => $row['is_constraint']), $this->Protected)) && !self::SafeGroup($members))
			{
				throw new SchemaReleaseException('Expected one unconditional trigger or complementary immediate and deferred AFTER INSERT paths: ' . implode(', ', array_keys($members)));
			}
		}
		foreach ($this->Protected as $key => $incoming)
		{
			if ($incoming)
			{
				[$table, $name] = explode('/', substr($key, 8), 2);
				$this->Inspect($table, $name, $key, true, true, true);
			}
		}
	}

	private static function SafeGroup(array $members): bool
	{
		$first = reset($members);
		if (count($members) === 1)
		{
			return !$first['conditional'] && ($first['is_constraint']
				? $first['after_insert'] && $first['deferrable_immediate']
				: $first['fires_on_insert'] && in_array($first['tgenabled'], ['O', 'A'], true));
		}
		$constraints = array_filter($members, fn ($row) => $row['is_constraint']);
		if (count($members) !== 2 || count($constraints) !== 1)
		{
			return false;
		}
		$deferred = reset($constraints);
		$ordinary = array_values(array_diff_key($members, $constraints))[0];
		return $ordinary['after_insert'] && $deferred['after_insert'] && $deferred['deferrable_immediate']
			&& $ordinary['tgenabled'] === $deferred['tgenabled'] && in_array($ordinary['tgenabled'], ['O', 'A'], true)
			&& $ordinary['args'] === $deferred['args'] && self::Complementary($ordinary['definition'], $deferred['definition']);
	}

	/** Same table and trigger function, including across a drop and re-creation of the function. */
	private function Groups(): array
	{
		$groups = [];
		foreach (array_keys($this->Tables) as $table)
		{
			$query = $this->Pdo->prepare(<<<'SQL'
				SELECT t.tgname, t.tgfoid::regprocedure::text AS func, t.tgconstraint <> 0 AS is_constraint,
					-- Row (1) and INSERT (4), without BEFORE (2) or INSTEAD OF (64).
					(t.tgtype & 71) = 5 AS fires_on_insert, t.tgtype = 5 AS after_insert,
					t.tgqual IS NOT NULL AS conditional, t.tgenabled,
					t.tgdeferrable AND NOT t.tginitdeferred AS deferrable_immediate,
					encode(t.tgargs, 'hex') AS args, pg_get_triggerdef(t.oid) AS definition
				FROM pg_trigger t WHERE t.tgrelid = to_regclass(?) AND NOT t.tgisinternal
				SQL);
			$query->execute([$this->Qualified($table)]);
			foreach ($query->fetchAll(\PDO::FETCH_ASSOC) as $row)
			{
				$groups[$table . '/' . $row['func']]['trigger:' . $table . '/' . $row['tgname']] = $row;
			}
		}
		return $groups;
	}

	private function Qualified(string $table): string
	{
		[$schema, $name] = str_contains($table, '.') ? explode('.', $table, 2) : [$this->Pdo->query('SELECT current_schema()')->fetchColumn(), $table];
		return RoleNames::Quote($schema) . '.' . RoleNames::Quote($name);
	}

	private static function Complementary(string $ordinary, string $deferred): bool
	{
		$immediate = SqlText::TriggerCondition($ordinary);
		$delayed = SqlText::TriggerCondition($deferred);

		// WHEN runs twice. Equal text is insufficient for volatile operands, so accept
		// a row flag or the lookup's comparison of a setting with a text column.
		$column = 'new\.(?:"(?:[^"]|"")+"|[a-z_][\w$]*)';
		$setting = "\(NULLIF\(current_setting\('[a-zA-Z_][\w.]*'::text, true\), ''::text\) = " . $column . '\)';
		if (preg_match('/^\((' . $column . '|' . $setting . ') IS TRUE\)$/D', $delayed, $match) !== 1)
		{
			return false;
		}

		return $immediate === '(' . $match[1] . ' IS NOT TRUE)';
	}
}
