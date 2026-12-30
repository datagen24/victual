<?php

namespace Victual\Services\OAuth;

/**
 * Creates and deletes MCP clients at Keycloak's registration endpoint (ADR-0055 decision 8 and
 * question 32). The one part of Victual that is specific to Keycloak.
 *
 * What a client looks like is the recipe in deploy/keycloak/adapter-recipe.json, whose reference
 * implementation is adapter.mjs beside it. The recipe is not in the application's image, so it is
 * repeated here, and OAuthRegistrationTest compares the two.
 *
 * The credential is the pod's service-account token. It can create clients and nothing else, so
 * deleting one takes the registration token that Keycloak returned for it.
 */
class KeycloakClients
{
	public const RECIPE_VERSION = 5;
	public const SLOTS = 32;
	/** How long a freed slot stays unused: the life of a token that still names it, and the clock skew. */
	public const SLOT_QUARANTINE_SECONDS = 360;
	public const GRANT_SCOPE_PREFIX = 'victual-grant:';
	public const DESCRIPTION = 'MCP client registered by Victual';
	public const DEFAULT_SCOPES = ['basic', 'acr', 'profile', 'email', 'victual-mcp-audience', 'victual-groups'];
	public const OPTIONAL_SCOPES = [OAuthScopes::READ_BASE, OAuthScopes::READ_MEDICATIONS, OAuthScopes::READ_ALL, OAuthScopes::SHOPPING, OAuthScopes::STOCK, OAuthScopes::CATALOG];

	private const ADAPTER_CLIENT_ID = 'victual-registration-adapter';
	private const DISCOVERY_SUFFIX = '/.well-known/openid-configuration';

	public function __construct(private readonly ProviderHttp $Http)
	{
	}

	/** @return string[] The names of the recipe's slots, slot-01 upwards */
	public static function Slots(): array
	{
		return array_map(fn (int $number) => sprintf('slot-%02d', $number), range(1, self::SLOTS));
	}

	/**
	 * Creates the client.
	 *
	 * @param string[] $redirectUris
	 * @return string Its registration token, which Keycloak shows only once
	 * @throws \Exception When Keycloak refuses or does not answer, in which case the client may exist all the same
	 */
	public function Create(string $clientId, array $redirectUris, string $slot): string
	{
		try
		{
			$credential = $this->AdapterToken();
		}
		catch (\Exception $ex)
		{
			throw new ClientNotCreatedException($ex->getMessage(), $ex->getCode(), $ex);
		}

		try
		{
			$created = $this->Http->Send('POST', self::RegistrationUrl(), $credential, 201, self::Representation($clientId, $redirectUris, $slot));
		}
		catch (\RuntimeException $ex)
		{
			if (in_array($ex->getCode(), [400, 401, 403], true))
			{
				throw new ClientNotCreatedException($ex->getMessage(), $ex->getCode(), $ex);
			}

			throw $ex;
		}

		$token = $created['registrationAccessToken'] ?? null;

		return is_string($token) && $token !== '' ? $token : throw new \RuntimeException('Keycloak registered a client without returning its registration token');
	}

	/**
	 * Makes sure that the client does not exist.
	 *
	 * Keycloak answers 401 both for a client that is gone and for a token it no longer accepts, and a
	 * slot must not be given away in the second case. Registering the client again tells them apart:
	 * Keycloak refuses an id that is in use. Where it was gone, the new one is deleted.
	 *
	 * @param string|null $registrationToken Null when it cannot be read any more
	 * @param string[] $redirectUris
	 * @throws \Exception When it may still exist
	 */
	public function Delete(string $clientId, #[\SensitiveParameter] ?string $registrationToken, array $redirectUris, string $slot): void
	{
		$url = self::RegistrationUrl() . '/' . rawurlencode($clientId);

		if ($registrationToken !== null)
		{
			try
			{
				$this->Http->Send('DELETE', $url, $registrationToken, 204);

				return;
			}
			catch (\RuntimeException $ex)
			{
				if ($ex->getCode() !== 401)
				{
					throw $ex;
				}
			}
		}

		$this->Http->Send('DELETE', $url, $this->Create($clientId, $redirectUris, $slot), 204);
	}

	/** @return array<string, mixed> The client as Keycloak represents it */
	public static function Representation(string $clientId, array $redirectUris, string $slot): array
	{
		return [
			'clientId' => $clientId,
			'enabled' => true,
			'protocol' => 'openid-connect',
			'publicClient' => true,
			'description' => self::DESCRIPTION,
			'standardFlowEnabled' => true,
			'directAccessGrantsEnabled' => false,
			'implicitFlowEnabled' => false,
			'serviceAccountsEnabled' => false,
			'fullScopeAllowed' => false,
			'consentRequired' => true,
			'attributes' => [
				'pkce.code.challenge.method' => 'S256',
				'victual.owner' => self::ADAPTER_CLIENT_ID,
				'victual.recipe' => (string)self::RECIPE_VERSION,
				'victual.grant-slot' => $slot
			],
			'redirectUris' => $redirectUris,
			'defaultClientScopes' => [...self::DEFAULT_SCOPES, self::GRANT_SCOPE_PREFIX . $slot],
			'optionalClientScopes' => self::OPTIONAL_SCOPES
		];
	}

	/** An access token for the adapter's client. */
	private function AdapterToken(): string
	{
		// Read each time, because the kubelet replaces it before it expires
		$assertion = trim((string)@file_get_contents(VICTUAL_OAUTH_ASSERTION_FILE));

		if ($assertion === '')
		{
			throw new \RuntimeException('OAUTH_ASSERTION_FILE cannot be read or is empty');
		}

		$answer = $this->Http->Post(ProviderHttp::Endpoint($this->Http->Discover(), 'token_endpoint'), [
			'grant_type' => 'client_credentials',
			'client_id' => self::ADAPTER_CLIENT_ID,
			'client_assertion_type' => 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer',
			'client_assertion' => $assertion
		]);
		$token = $answer['access_token'] ?? null;

		return is_string($token) && $token !== '' ? $token : throw new \RuntimeException('the token endpoint answered without an access token');
	}

	/**
	 * Keycloak's own registration endpoint. The discovery document cannot say where it is, because
	 * it names Victual's instead. Below the address the document is read from, which is the one
	 * that Victual can reach.
	 */
	private static function RegistrationUrl(): string
	{
		$discovery = OAuthSettings::DiscoveryUrl();
		$realm = str_ends_with($discovery, self::DISCOVERY_SUFFIX) ? substr($discovery, 0, -strlen(self::DISCOVERY_SUFFIX)) : rtrim(VICTUAL_OAUTH_ISSUER, '/');

		return $realm . '/clients-registrations/default';
	}
}
