<?php

namespace Victual\Services\Database;

/**
 * The stored credential a request was authenticated with, by row id (ADR-0063 decision 2). The
 * database reads the row and derives from it who the transaction acts for and what they may do, so
 * this holds no user and no permission.
 */
final class PrincipalReference
{
	private function __construct(
		/** The victual_auth function that takes the id */
		public readonly string $EntryPoint,
		public readonly int $CredentialId
	)
	{
	}

	/** Whether a transaction acts for a user through it. A service credential acts for its service account. */
	public function ActsForAUser(): bool
	{
		return $this->EntryPoint !== 'establish_service';
	}

	/** A row of sessions. */
	public static function Session(int $id): self
	{
		return new self('establish_session', $id);
	}

	/** A row of api_keys with a type a user can be issued. */
	public static function ApiKey(int $id): self
	{
		return new self('establish_api_key', $id);
	}

	/** A row of victual_auth.service_credentials, independent of any backing API key id. */
	public static function Service(int $id): self
	{
		return new self('establish_service', $id);
	}
}
