<?php

namespace Victual\Services\OAuth;

use Victual\Services\DatabaseService;

/** A workload token names one local credential. Delegated scopes never contribute permissions. */
final class ServiceAccessTokens
{
	private function __construct(
		public readonly int $CredentialId,
		public readonly ?int $WorkerId,
		public readonly array $Leaves
	)
	{
	}

	/** Called after the common signature, issuer, audience, type and expiry checks. */
	public static function Resolve(\stdClass $claims): self
	{
		$client = $claims->azp ?? null;
		$subject = $claims->sub ?? null;
		$issued = $claims->iat ?? null;
		$scope = $claims->scope ?? '';
		if (($claims->victual_service ?? null) !== true || property_exists($claims, 'victual_client') || property_exists($claims, 'act')
			|| !is_string($scope) || preg_match('/(?:^|\s)victual(?:-grant)?:/', $scope)
			|| !is_string($client) || in_array($client, ['', OAuthSettings::CLIENT_ID, AccessTokenValidator::EXCHANGER, 'victual-registration-adapter', 'victual-workload-disabler', 'victual-session-poller', 'victual-scim'], true)
			|| !is_string($subject) || $subject === '' || !is_string($claims->jti ?? null) || $claims->jti === '' || strlen($claims->jti) > 255
			|| !is_int($issued) || $issued > time() + 60 || $claims->exp <= $issued || $claims->exp - $issued > 300)
		{
			throw new InvalidAccessTokenException('Invalid service access token');
		}

		// Re-read the pin and revocations on every request. A subsequently linked identity
		// or a delegated registration makes a workload binding ambiguous. Refuse either.
		$row = DatabaseService::GetInstance()->ExecuteCredentialStatement(
			'SELECT c.id, c.worker_id, array_to_json(p.leaves) AS leaves
			 FROM victual_auth.service_credentials c
			 JOIN victual_auth.service_accounts a ON a.id = c.service_account_id
			 JOIN victual_auth.package_versions p USING (package, version)
			 LEFT JOIN label_workers w ON w.id = c.worker_id
			 WHERE c.issuer = ? AND c.client_id = ? AND c.subject = ? AND c.api_key_id IS NULL
			   AND c.revoked_at IS NULL AND a.revoked_at IS NULL AND (c.worker_id IS NULL OR w.active = 1)
			   AND NOT EXISTS (SELECT FROM victual_auth.retired_package_versions r WHERE r.package = c.package AND r.version = c.version)
			   AND NOT EXISTS (SELECT FROM user_identities i WHERE i.issuer = c.issuer AND i.subject = c.subject)
			   AND NOT EXISTS (SELECT FROM oauth_clients o WHERE o.client_id = c.client_id)',
			[VICTUAL_OAUTH_ISSUER, $client, $subject])->fetch(\PDO::FETCH_ASSOC);
		if (!$row)
		{
			throw new InvalidAccessTokenException('The service credential is unavailable');
		}

		return new self((int)$row['id'], $row['worker_id'] === null ? null : (int)$row['worker_id'], json_decode($row['leaves'], true, flags: JSON_THROW_ON_ERROR));
	}

	/** Label routes have their own authentication branch and check the route and worker together. */
	public static function LabelWorker(#[\SensitiveParameter] string $jwt): ?array
	{
		try
		{
			$token = DatabaseService::GetInstance()->RunCredentialWork(
				fn () => (new AccessTokenValidator(SigningKeyStore::GetInstance()))->Validate($jwt));
		}
		catch (InvalidAccessTokenException)
		{
			return null;
		}

		return $token instanceof self && $token->WorkerId !== null
			? ['worker_id' => $token->WorkerId, 'service_credential_id' => $token->CredentialId, 'leaves' => $token->Leaves]
			: null;
	}
}
