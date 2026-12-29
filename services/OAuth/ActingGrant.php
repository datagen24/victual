<?php

namespace Victual\Services\OAuth;

/** The grant the current request acts under: who approved which client, and for which scopes. */
class ActingGrant
{
	/**
	 * @param string $ClientId The client as the authorization server names it
	 * @param string[] $Scopes What this request may use: the token's scopes within the ceiling
	 * @param string[] $Ceiling What the grant allows at most
	 */
	public function __construct(
		public readonly int $GrantId,
		public readonly int $UserId,
		public readonly string $ClientId,
		public readonly array $Scopes,
		public readonly array $Ceiling
	) {
	}

	/** Whether the request may change nothing (ADR-0055 decision 5). */
	public function IsReadOnly(): bool
	{
		return OAuthScopes::AreReadOnly($this->Scopes);
	}
}
