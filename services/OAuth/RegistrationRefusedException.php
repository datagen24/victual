<?php

namespace Victual\Services\OAuth;

/** A client registration that is not carried out. The message is shown to the client. */
class RegistrationRefusedException extends \Exception
{
	/**
	 * @param string $Error An error code of RFC 7591 section 3.2.2, or one of RFC 6749 for a refusal that is not about the request
	 * @param int|null $RetryAfter Seconds after which the same request may succeed
	 */
	public function __construct(public readonly string $Error, string $message, public readonly int $Status = 400, public readonly ?int $RetryAfter = null)
	{
		parent::__construct($message);
	}
}
