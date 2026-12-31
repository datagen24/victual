<?php

namespace Victual\Services\OAuth;

use Victual\Services\AuthAuditService;
use Victual\Services\BaseService;
use Victual\Services\DatabaseService;
use Victual\Services\UsersService;

/**
 * Finds the user, the client and the grant behind an accepted token (plan 47, "Token checks on
 * /api", steps 4 and 5). All of it is read from the database on every request, so removing a
 * link, disabling the user, freeing the client or revoking the grant takes effect on the next one.
 *
 * The statements run on the raw connection, whose writes do not advance the changed time that
 * clients poll: recording that a token was used changes no household data.
 */
class AccessTokenGrants extends BaseService
{
	private ?ActingGrant $Acting = null;

	/**
	 * The grant the token acts under. The first token of a client and user creates it, with the
	 * client's registered scopes as its ceiling, because Keycloak holds the consent and a token is
	 * how Victual learns of it. The first request of each accepted token is written to the
	 * authentication audit, and a request that cannot be recorded fails and leaves no grant.
	 *
	 * @throws InvalidAccessTokenException When no enabled user, live client or unrevoked grant is behind it
	 */
	public function Resolve(AccessToken $token, ?string $remoteAddress): ActingGrant
	{
		return DatabaseService::GetInstance()->InTransaction(fn () => $this->ResolveInTransaction($token, $remoteAddress));
	}

	private function ResolveInTransaction(AccessToken $token, ?string $remoteAddress): ActingGrant
	{
		$userId = $this->Value('SELECT user_id FROM user_identities i WHERE issuer = ? AND subject = ?
			AND NOT EXISTS (SELECT FROM victual_auth.service_credentials c WHERE c.issuer = i.issuer AND c.subject = i.subject)', [VICTUAL_OAUTH_ISSUER, $token->Subject]);

		// One answer for both, so that a disabled account is not told apart from an unknown one
		if ($userId === null || UsersService::GetInstance()->IsDisabled((int)$userId))
		{
			throw new InvalidAccessTokenException('The access token is for an account that is not linked to an enabled Victual user');
		}

		// Cleanup takes FOR UPDATE. Wait for it and recheck the live registration, or
		// keep it until the grant commits. Concurrent first uses can still share the lock.
		$client = $this->Run('SELECT id, client_id FROM oauth_clients
			WHERE slot = ? AND freed_at IS NULL AND registration_token IS NOT NULL
			AND NOT EXISTS (SELECT FROM victual_auth.service_credentials c WHERE c.client_id = oauth_clients.client_id) FOR KEY SHARE', [$token->Slot])->fetch(\PDO::FETCH_ASSOC);

		if ($client === false)
		{
			throw new InvalidAccessTokenException('The access token is from a client that is not registered');
		}

		$grant = $this->GrantOf((int)$client['id'], (int)$userId);

		if ($grant['revoked'])
		{
			throw new InvalidAccessTokenException('The access of this client was revoked');
		}

		$ceiling = OAuthScopes::Known(json_decode($grant['scope_ceiling'], true));

		$acting = new ActingGrant((int)$grant['id'], (int)$userId, $client['client_id'], OAuthScopes::Within($token->Scopes, $ceiling), $ceiling);
		$this->RecordUse($acting, (int)$client['id']);
		AuthAuditService::GetInstance()->RecordTokenExchange($token, $acting, $remoteAddress);

		return $acting;
	}

	/** Records the grant that authenticated the current request. */
	public function SetActing(ActingGrant $grant): void
	{
		$this->Acting = $grant;
	}

	/** The grant that authenticated the current request, or null when it was not an access token. */
	public function GetActing(): ?ActingGrant
	{
		return $this->Acting;
	}

	/** @return array{id: int, scope_ceiling: string, revoked: bool} The ceiling as a JSON array */
	private function GrantOf(int $clientId, int $userId): array
	{
		$select = 'SELECT id, array_to_json(scope_ceiling) AS scope_ceiling, revoked_at IS NOT NULL AS revoked
			FROM oauth_grants WHERE oauth_client_id = ? AND user_id = ?';
		$grant = $this->Run($select, [$clientId, $userId])->fetch(\PDO::FETCH_ASSOC);

		if ($grant === false)
		{
			// Two first requests can arrive together: one inserts and both read the same row
			$this->Run('INSERT INTO oauth_grants (oauth_client_id, user_id, scope_ceiling)
				SELECT id, ?, scopes FROM oauth_clients WHERE id = ?
				ON CONFLICT (oauth_client_id, user_id) DO NOTHING', [$userId, $clientId]);
			$grant = $this->Run($select, [$clientId, $userId])->fetch(\PDO::FETCH_ASSOC);
		}

		return $grant;
	}

	/**
	 * Stamps the use at most once a minute, because every request of an assistant comes through here,
	 * and adds the scopes that were not used before.
	 */
	private function RecordUse(ActingGrant $grant, int $clientId): void
	{
		$this->Run("UPDATE oauth_grants g SET last_used_at = now(), used_scopes = ARRAY(SELECT unnest(g.used_scopes) UNION SELECT unnest(s.scopes))
			FROM (SELECT ARRAY(SELECT json_array_elements_text(?::JSON)) AS scopes) s
			WHERE g.id = ? AND (g.last_used_at < now() - interval '1 minute' OR NOT g.used_scopes @> s.scopes)", [json_encode($grant->Scopes), $grant->GrantId]);
		$this->Run('UPDATE oauth_clients SET first_used_at = now() WHERE id = ? AND first_used_at IS NULL', [$clientId]);
	}

	private function Value(string $sql, array $parameters): mixed
	{
		$value = $this->Run($sql, $parameters)->fetchColumn();

		return $value === false ? null : $value;
	}

	private function Run(string $sql, array $parameters): \PDOStatement
	{
		$statement = DatabaseService::GetInstance()->GetDbConnectionRaw()->prepare($sql);
		$statement->execute($parameters);

		return $statement;
	}
}
