<?php

namespace Victual\Services\OAuth;

use Victual\Controllers\Api\EObjectNotFound;
use Victual\Services\BaseService;
use Victual\Services\DatabaseService;

/**
 * The clients a user has let act for them, and how they stop one (ADR-0055 decision 6). Raw
 * statements, because this changes no household data.
 */
class ConnectedApps extends BaseService
{
	/** @return array<int, array<string, mixed>> The user's grants that are not revoked, the last used first */
	public function Of(int $userId): array
	{
		$grants = $this->Run('SELECT g.id, c.client_id, c.name, array_to_json(c.redirect_uris) AS redirect_uris, array_to_json(g.used_scopes) AS used_scopes, g.first_used_at, g.last_used_at
			FROM oauth_grants g JOIN oauth_clients c ON c.id = g.oauth_client_id
			WHERE g.user_id = ? AND g.revoked_at IS NULL AND c.freed_at IS NULL ORDER BY g.last_used_at DESC, g.id DESC', [$userId])->fetchAll(\PDO::FETCH_ASSOC);

		return array_map(fn (array $grant) => [
			'redirect_uris' => json_decode($grant['redirect_uris'], true),
			'used_scopes' => OAuthScopes::Known(json_decode($grant['used_scopes'], true))
		] + $grant, $grants);
	}

	/**
	 * Ends the user's grant. A token is resolved through it on every request, so the next one is
	 * refused, whether or not Keycloak can be reached. The client is then removed there, unless
	 * another user still uses it. A removal that fails is tried again at the next registration.
	 *
	 * @throws EObjectNotFound When the user has no such grant
	 */
	public function Revoke(int $userId, int $grantId): void
	{
		// Committed before Keycloak is asked, so that nothing there can undo it
		$clientId = DatabaseService::GetInstance()->InTransaction(fn () => $this->Run('UPDATE oauth_grants SET revoked_at = now()
			WHERE id = ? AND user_id = ? AND revoked_at IS NULL RETURNING oauth_client_id', [$grantId, $userId])->fetchColumn());

		if ($clientId === false)
		{
			throw new EObjectNotFound('The user has no such connected app');
		}

		if (OAuthSettings::HasRegistration())
		{
			ClientRegistrations::GetInstance()->RemoveUnused((int)$clientId);
		}
	}

	private function Run(string $sql, array $parameters): \PDOStatement
	{
		$statement = DatabaseService::GetInstance()->GetDbConnectionRaw()->prepare($sql);
		$statement->execute($parameters);

		return $statement;
	}
}
