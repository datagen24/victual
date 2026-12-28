<?php

namespace Victual\Services\Database\Schema;

/** What an operator asked of one migration run. */
class ReleaseOptions
{
	public function __construct(
		public readonly bool $AllowObjectDowngrade = false,
		public readonly bool $Batched = false,
		public readonly bool $RebindRoles = false
	)
	{
	}
}
