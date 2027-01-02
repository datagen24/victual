<?php

namespace Victual\Services\Database;

/**
 * The stored credential a request was authenticated with, by row id (ADR-0063 decision 2). The
 * database reads the row and derives from it who the transaction acts for and what they may do, so
 * this holds no user and no permission.
 */
final class PrincipalReference
{
	/** @param string[]|null $Scopes The validated token's scopes. An empty list grants nothing. */
	private function __construct(
		/** The victual_auth function that takes the id */
		public readonly string $EntryPoint,
		public readonly int $CredentialId,
		public readonly ?array $Scopes = null,
		public readonly ?string $Profile = null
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

	/**
	 * The originating grant of a delegated token, including one exchanged by MCP.
	 * @param string[] $scopes Scopes within the grant when the token was validated
	 */
	public static function Token(int $grantId, array $scopes, string $profile = 'standard'): self
	{
		return new self('establish_token', $grantId, $scopes, $profile);
	}

	/** A row of victual_auth.service_credentials, independent of any backing API key id. */
	public static function Service(int $id): self
	{
		return new self('establish_service', $id);
	}
}
