<?php

namespace Victual\Services\OAuth;

/** A sign-in through the authorization server that opened no session. */
class LoginRefusedException extends \Exception
{
	/** @param string $Outcome One of LoginFlow's constants */
	public function __construct(public readonly string $Outcome)
	{
		parent::__construct('The sign-in was refused: ' . $Outcome);
	}
}
