<?php

namespace Victual\Services\Database;

/** An expected refusal thrown through the operation's transaction before rendering its response. */
final class DomainRefusal extends \RuntimeException
{
	public function __construct(string $message, int $status, public readonly ?string $wireError = null)
	{
		parent::__construct($message, $status);
	}
}
