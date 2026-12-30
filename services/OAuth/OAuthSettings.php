<?php

namespace Victual\Services\OAuth;

use Victual\Middleware\Auth\DefaultAuthMiddleware;

/**
 * The OAuth settings (ADR-0055), and the addresses and challenges derived from them.
 *
 * No issuer means Classic mode: a bearer token is ignored as it always was, and the metadata
 * routes do not exist.
 */
class OAuthSettings
{
	/** Where RFC 9728 puts a protected resource's metadata. The resource's path is appended to it. */
	public const METADATA_PATH = '/.well-known/oauth-protected-resource';

	/** The one scope the metadata and a 401 advertise, so that a first connection is read-only (ADR-0055 decision 5). */
	private const ADVERTISED_SCOPE = OAuthScopes::READ_BASE;

	/** The realm client Victual signs people in as (ADR-0067 decision 1). The recipe in deploy/keycloak names it. */
	public const CLIENT_ID = 'victual';

	/** Where the authorization server sends the browser back to, relative to the application. */
	public const CALLBACK_PATH = '/oauth/callback';

	public static function IsEnabled(): bool
	{
		return VICTUAL_OAUTH_ISSUER !== '';
	}

	/** Whether Victual can send a browser to the issuer to sign in, which needs the client's secret. */
	public static function HasClient(): bool
	{
		return self::IsEnabled() && VICTUAL_OAUTH_CLIENT_SECRET !== '';
	}

	/**
	 * Whether people can sign in to the browser through the issuer. Not where a reverse proxy
	 * signs them in: Victual's own login opens nothing there.
	 */
	public static function OffersLogin(): bool
	{
		return self::HasClient() && is_a(VICTUAL_AUTH_CLASS, DefaultAuthMiddleware::class, true);
	}

	/**
	 * Whether apps can register here. That takes the pod's service-account token, which Keycloak
	 * accepts as the registration adapter's credential, and the key that the registration tokens are
	 * encrypted with.
	 */
	public static function HasRegistration(): bool
	{
		return self::IsEnabled() && VICTUAL_OAUTH_ASSERTION_FILE !== '' && VICTUAL_OAUTH_REGISTRATION_KEY !== '';
	}

	/**
	 * The redirect URI, which has to be the one the realm registers for the client. Derived from the
	 * API's public address and not from the request, whose Host header anyone can set.
	 */
	public static function RedirectUri(): string
	{
		return self::PublicUrl() . self::CALLBACK_PATH;
	}

	/** Where the browser goes after logging out at the authorization server. The realm registers it too. */
	public static function PostLogoutRedirectUri(): string
	{
		return self::PublicUrl() . '/';
	}

	private static function PublicUrl(): string
	{
		return substr(VICTUAL_OAUTH_API_AUDIENCE, 0, -strlen('/api'));
	}

	/**
	 * Where the issuer's discovery document is read. OAUTH_DISCOVERY_URL exists because the
	 * issuer's public address may not be reachable from inside the cluster.
	 */
	public static function DiscoveryUrl(): string
	{
		return VICTUAL_OAUTH_DISCOVERY_URL !== ''
			? VICTUAL_OAUTH_DISCOVERY_URL
			: rtrim(VICTUAL_OAUTH_ISSUER, '/') . '/.well-known/openid-configuration';
	}

	/**
	 * Whether the request path is one that serves the metadata: the RFC 9728 path of the API, or
	 * the root path. Both are relative to the host and not to VICTUAL_BASE_PATH.
	 */
	public static function IsMetadataPath(string $path): bool
	{
		return self::IsEnabled() && in_array($path, [self::METADATA_PATH, self::ResourceMetadataPath()], true);
	}

	/** @return array<string, mixed> The API's protected-resource metadata (RFC 9728 section 2) */
	public static function ResourceMetadata(): array
	{
		return [
			'resource' => VICTUAL_OAUTH_API_AUDIENCE,
			'authorization_servers' => [VICTUAL_OAUTH_ISSUER],
			'scopes_supported' => [self::ADVERTISED_SCOPE],
			'bearer_methods_supported' => ['header'],
			'resource_name' => 'Victual API'
		];
	}

	/**
	 * The WWW-Authenticate value for a refused request (RFC 6750 section 3, RFC 9728 section 5.1).
	 *
	 * @param string|null $error An RFC 6750 error code, or null when the request had no credential
	 * @param string $description Plain ASCII without quotes or backslashes
	 * @param string[] $scopes The scopes to ask for, by default the one that is advertised
	 */
	public static function Challenge(?string $error = null, string $description = '', array $scopes = [self::ADVERTISED_SCOPE]): string
	{
		$parameters = ['resource_metadata' => self::ResourceMetadataUrl()];

		if ($error !== null)
		{
			$parameters['error'] = $error;
			$parameters['error_description'] = $description;
		}

		$parameters['scope'] = implode(' ', $scopes);

		return 'Bearer ' . implode(', ', array_map(
			fn (string $name, string $value) => $name . '="' . $value . '"',
			array_keys($parameters),
			$parameters
		));
	}

	private static function ResourceMetadataPath(): string
	{
		return self::METADATA_PATH . parse_url(VICTUAL_OAUTH_API_AUDIENCE, PHP_URL_PATH);
	}

	private static function ResourceMetadataUrl(): string
	{
		$path = (string)parse_url(VICTUAL_OAUTH_API_AUDIENCE, PHP_URL_PATH);

		return substr(VICTUAL_OAUTH_API_AUDIENCE, 0, -strlen($path)) . self::ResourceMetadataPath();
	}
}
