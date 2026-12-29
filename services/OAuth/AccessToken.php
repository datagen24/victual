<?php

namespace Victual\Services\OAuth;

/** The claims of an access token that AccessTokenValidator accepted. */
class AccessToken
{
	/**
	 * @param string $Id The token's own identifier, jti
	 * @param string $Exchanger The client that obtained the token by exchange
	 * @param string|null $ActSubject The subject of the token's act claim, when it has one
	 * @param string $Subject The issuer's identifier of the user
	 * @param string $Slot The grant slot of the client the user approved
	 * @param string[] $Scopes Scope names as the token lists them, including ones Victual does not define
	 */
	public function __construct(
		public readonly string $Id,
		public readonly string $Exchanger,
		public readonly ?string $ActSubject,
		public readonly string $Subject,
		public readonly string $Slot,
		public readonly array $Scopes
	) {
	}
}
