<?php

namespace Victual\Services\Database\Schema;

/** One file under db/pgsql/schema/: a function, a view, a trigger or a reconciler. */
class ManagedObject
{
	public const FUNCTION = 'function';
	public const VIEW = 'view';
	public const TRIGGER = 'trigger';
	public const RECONCILER = 'reconciler';

	/**
	 * @param string $name As PostgreSQL stores it; "<table>/<trigger>" for a trigger, and
	 *                     "<schema>.<name>" outside the application's own schema
	 * @param string[] $depends The @depends header
	 * @param string|null $ownerPurpose The role purpose that owns a SECURITY DEFINER function
	 */
	public function __construct(
		public readonly string $Kind,
		public readonly string $Name,
		public readonly string $Path,
		public readonly string $Text,
		public readonly array $Depends = [],
		public readonly ?string $OwnerPurpose = null
	)
	{
	}

	public function Key(): string
	{
		return $this->Kind . ':' . $this->Name;
	}

	public function IsSecurityDefiner(): bool
	{
		return $this->OwnerPurpose !== null;
	}

	public function IsConstraintTrigger(): bool
	{
		return $this->Kind === self::TRIGGER
			&& preg_match('/^\s*CREATE\s+CONSTRAINT\s+TRIGGER\b/i', SqlText::Skeleton($this->Text)) === 1;
	}

	/** The hash of the file itself. Role names are not in it, so every deployment of an image agrees on it. */
	public function FileHash(): string
	{
		return hash('sha256', $this->Text);
	}

	/** The hash of what is applied: the text with role names in it, and the runner's format version. */
	public function SourceHash(RoleNames $roles): string
	{
		return hash('sha256', 'format ' . ManagedSchema::FORMAT_VERSION . "\n" . $roles->Substitute($this->Text));
	}
}
