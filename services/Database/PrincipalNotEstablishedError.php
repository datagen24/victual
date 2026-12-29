<?php

namespace Victual\Services\Database;

/**
 * The database did not accept who a transaction acts for, so nothing of it ran (ADR-0063 decision 3).
 *
 * An \Error, because it ends the request: the API controllers answer 400 to any \Exception, and this
 * is not a mistake in what the caller sent.
 */
class PrincipalNotEstablishedError extends \Error
{
	/** The credential ended after the request was authenticated with it. */
	private const CREDENTIAL_REFUSED = 'VC004';

	public function __construct(\PDOException $cause)
	{
		parent::__construct($cause->getCode() === self::CREDENTIAL_REFUSED ? 'Unauthorized' : 'The database did not accept who this request acts for', 0, $cause);
	}

	public function HttpStatus(): int
	{
		return $this->getPrevious()->getCode() === self::CREDENTIAL_REFUSED ? 401 : 500;
	}
}
