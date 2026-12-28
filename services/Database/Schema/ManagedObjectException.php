<?php

namespace Victual\Services\Database\Schema;

/** PostgreSQL refused a managed file; keeps the SQLSTATE, which a batched release acts on. */
class ManagedObjectException extends SchemaReleaseException
{
	public readonly string $SqlState;

	public function __construct(ManagedObject $object, \PDOException $previous)
	{
		$this->SqlState = ManagedSchemaPass::SqlState($previous);

		parent::__construct($object->Path . ' could not be applied: ' . $previous->getMessage(), 0, $previous);
	}
}
