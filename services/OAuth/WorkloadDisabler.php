<?php

namespace Victual\Services\OAuth;

use PDO;

/**
 * Reconcile permanent local revocations with the Keycloak clients the deployment
 * authorizes this worker to manage. Only the worker has its projected assertion.
 */
final class WorkloadDisabler
{
	public const CLIENT_ID = 'victual-workload-disabler';
	private const RESERVED = [
		OAuthSettings::CLIENT_ID, AccessTokenValidator::EXCHANGER, self::CLIENT_ID,
		'victual-registration-adapter', 'victual-session-poller', 'victual-scim'
	];

	public function __construct(
		private readonly PDO $db,
		private readonly ProviderHttp $http = new ProviderHttp(),
		private readonly string $assertionFile = VICTUAL_OAUTH_ASSERTION_FILE
	) {
	}

	/** @param list<array{client_id: string, subject: string, id: string}> $targets */
	public function Reconcile(array $targets): void
	{
		self::ValidateTargets($targets);
		[$tokenUrl, $clientsUrl] = self::Endpoints();
		$revoked = $this->db->prepare('SELECT 1 FROM victual_auth.service_credentials c
			JOIN victual_auth.service_accounts a ON a.id = c.service_account_id
			WHERE c.api_key_id IS NULL AND c.issuer = ? AND c.client_id = ? AND c.subject = ?
				AND (c.revoked_at IS NOT NULL OR a.revoked_at IS NOT NULL)');

		$token = null;
		$failed = false;
		foreach ($targets as $target)
		{
			$revoked->execute([VICTUAL_OAUTH_ISSUER, $target['client_id'], $target['subject']]);
			if (!$revoked->fetchColumn())
			{
				continue;
			}
			try
			{
				$token ??= $this->Token($tokenUrl);
				$this->Disable($clientsUrl . $target['id'], $token, $target);
			}
			catch (\Exception)
			{
				// An unavailable client must not prevent the remaining revocations.
				// Retry on the next run without retaining the provider's error or request.
				$failed = true;
				$token = null;
			}
		}
		if ($failed)
		{
			throw new \RuntimeException('Could not confirm every revoked workload is disabled');
		}
	}

	private static function ValidateTargets(array $targets): void
	{
		if (!$targets || !array_is_list($targets))
		{
			throw new \InvalidArgumentException('Expected a nonempty workload list');
		}
		$seen = [];
		foreach ($targets as $target)
		{
			if (!is_array($target) || count($target) !== 3
				|| !is_string($target['client_id'] ?? null) || !preg_match('/^[a-zA-Z0-9._-]{1,255}$/D', $target['client_id'])
				|| in_array($target['client_id'], self::RESERVED, true)
				|| !is_string($target['subject'] ?? null) || !preg_match('/^[a-zA-Z0-9._-]{1,255}$/D', $target['subject'])
				|| !is_string($target['id'] ?? null) || !preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D', $target['id']))
			{
				throw new \InvalidArgumentException('Invalid workload target');
			}
			foreach ($target as $field => $value)
			{
				if (isset($seen[$field][$value]))
				{
					throw new \InvalidArgumentException('Duplicate workload identity');
				}
				$seen[$field][$value] = true;
			}
		}
	}

	/** Pin both endpoints to the configured Keycloak address, including its optional path prefix. */
	private static function Endpoints(): array
	{
		$base = '#^(https?://(?:[a-zA-Z0-9.-]+|\[[0-9a-fA-F:]+\])(?::[0-9]{1,5})?(?:/[a-zA-Z0-9_-]+)*)/realms/([a-zA-Z0-9_-]+)';
		if (!preg_match($base . '/?$#D', VICTUAL_OAUTH_ISSUER, $issuer)
			|| !preg_match($base . '/\.well-known/openid-configuration$#D', OAuthSettings::DiscoveryUrl(), $address)
			|| $issuer[2] !== $address[2])
		{
			throw new \RuntimeException('Expected a Keycloak issuer and discovery URL for the same realm');
		}
		return [
			$address[1] . '/realms/' . $address[2] . '/protocol/openid-connect/token',
			$address[1] . '/admin/realms/' . $address[2] . '/clients/'
		];
	}

	private function Token(string $url): string
	{
		$assertion = str_starts_with($this->assertionFile, '/') ? trim((string)@file_get_contents($this->assertionFile)) : '';
		if ($assertion === '')
		{
			throw new \RuntimeException('Missing workload assertion');
		}
		$reply = $this->http->Post($url, [
			'grant_type' => 'client_credentials',
			'client_id' => self::CLIENT_ID,
			'client_assertion_type' => 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer',
			'client_assertion' => $assertion
		]);
		$token = $reply['access_token'] ?? null;
		if (!is_string($token) || !preg_match('/^[a-zA-Z0-9._~-]+$/D', $token))
		{
			throw new \RuntimeException('Missing workload access token');
		}
		return $token;
	}

	private function Disable(string $url, #[\SensitiveParameter] string $token, array $target): void
	{
		$enabled = $this->Enabled($url, $token, $target);
		$user = $this->http->Send('GET', $url . '/service-account-user', $token, 200);
		if (($user['id'] ?? null) !== $target['subject'])
		{
			throw new \RuntimeException('Unexpected workload subject');
		}
		if ($enabled)
		{
			$this->http->Send('PUT', $url, $token, 204, ['enabled' => false]);
			if ($this->Enabled($url, $token, $target))
			{
				throw new \RuntimeException('The workload is still enabled');
			}
		}
	}

	private function Enabled(string $url, #[\SensitiveParameter] string $token, array $target): bool
	{
		$client = $this->http->Send('GET', $url, $token, 200);
		$expected = [
			'id' => $target['id'], 'clientId' => $target['client_id'], 'protocol' => 'openid-connect',
			'clientAuthenticatorType' => 'federated-jwt', 'publicClient' => false, 'serviceAccountsEnabled' => true,
			'standardFlowEnabled' => false, 'directAccessGrantsEnabled' => false, 'implicitFlowEnabled' => false
		];
		foreach ($expected as $property => $value)
		{
			if (($client[$property] ?? null) !== $value)
			{
				throw new \RuntimeException('Unexpected workload client');
			}
		}
		$attributes = $client['attributes'] ?? [];
		if (!is_bool($client['enabled'] ?? null) || ($attributes['jwt.credential.issuer'] ?? null) !== 'kubernetes'
			|| !is_string($attributes['jwt.credential.sub'] ?? null)
			|| !preg_match('/^system:serviceaccount:[a-z0-9-]+:[a-z0-9.-]+$/D', $attributes['jwt.credential.sub'])
			|| ($attributes['standard.token.exchange.enabled'] ?? 'false') !== 'false'
			|| ($attributes['oauth2.device.authorization.grant.enabled'] ?? 'false') !== 'false'
			|| ($attributes['oidc.ciba.grant.enabled'] ?? 'false') !== 'false')
		{
			throw new \RuntimeException('Expected a Kubernetes workload');
		}
		return $client['enabled'];
	}
}
