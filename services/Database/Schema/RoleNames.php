<?php

namespace Victual\Services\Database\Schema;

/**
 * Deployment roles by purpose (ADR-0063 decision 7 and ADR-0071).
 *
 * Role names belong to the whole PostgreSQL server, which Victual may share, so every name is
 * configurable: a prefix for all of them, and a name of its own for any one. A managed file names
 * a role by placeholder, {{role:stock_owner}}, and nothing in a file or a function body spells
 * a role's name.
 */
class RoleNames
{
	public const DEFAULT_PREFIX = 'victual_';

	/** Logins the deployment connects as. */
	public const LOGIN_PURPOSES = ['migrate', 'app', 'mqtt_publisher'];

	/** Roles nobody logs in as; each owns the SECURITY DEFINER functions of one area. */
	public const OWNER_PURPOSES = ['auth_owner', 'access_owner', 'stock_owner', 'household_owner', 'catalog_owner', 'labels_owner', 'events_owner'];

	/** @var array<string, string> purpose => role name */
	private array $Names = [];

	/**
	 * @param array<string, string> $overrides purpose => name; an empty name means "use the prefix"
	 */
	public function __construct(string $prefix = self::DEFAULT_PREFIX, array $overrides = [])
	{
		foreach ([...self::LOGIN_PURPOSES, ...self::OWNER_PURPOSES] as $purpose)
		{
			$name = ($overrides[$purpose] ?? '') !== '' ? $overrides[$purpose] : $prefix . $purpose;
			self::AssertValid($purpose, $name);
			$this->Names[$purpose] = $name;
		}

		foreach (array_count_values($this->Names) as $name => $uses)
		{
			if ($uses > 1)
			{
				throw new SchemaReleaseException('The database role "' . $name . '" is configured for more than one purpose: '
					. implode(', ', array_keys($this->Names, (string)$name, true)) . '. Each purpose needs a role of its own - see DB_ROLE_PREFIX.');
			}
		}
	}

	public static function FromConfiguration(): self
	{
		$overrides = [];

		foreach ([...self::LOGIN_PURPOSES, ...self::OWNER_PURPOSES] as $purpose)
		{
			$overrides[$purpose] = (string)constant('VICTUAL_DB_ROLE_' . strtoupper($purpose));
		}

		return new self((string)VICTUAL_DB_ROLE_PREFIX, $overrides);
	}

	/** @return array<string, string> purpose => role name */
	public function All(): array
	{
		return $this->Names;
	}

	public function Get(string $purpose): string
	{
		return $this->Names[$purpose] ?? throw new SchemaReleaseException('"' . $purpose . '" is not a database role purpose; expected one of ' . implode(', ', array_keys($this->Names)));
	}

	public function Quoted(string $purpose): string
	{
		return self::Quote($this->Get($purpose));
	}

	public static function Quote(string $identifier): string
	{
		return '"' . str_replace('"', '""', $identifier) . '"';
	}

	/** Replaces every {{role:purpose}} with the configured name, quoted as an identifier. */
	public function Substitute(string $sql): string
	{
		return preg_replace_callback('/\{\{role:([a-z_]+)\}\}/', fn ($match) => $this->Quoted($match[1]), $sql);
	}

	private static function AssertValid(string $purpose, string $name): void
	{
		// PostgreSQL truncates a longer name without an error, which would silently name another role.
		if (strlen($name) > 63 || preg_match('/^[A-Za-z_][A-Za-z0-9_.@-]*$/', $name) !== 1
			|| str_starts_with(strtolower($name), 'pg_') || in_array(strtolower($name), ['public', 'none'], true))
		{
			throw new SchemaReleaseException('"' . $name . '" cannot be the database role for "' . $purpose . '": a role name starts with a letter or an underscore, '
				. 'holds only letters, digits and _ . @ -, is at most 63 characters long, and is not reserved by PostgreSQL.');
		}
	}
}
