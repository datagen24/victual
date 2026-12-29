<?php

namespace Victual\Services\OAuth;

use GuzzleHttp\Client;
use GuzzleHttp\RequestOptions;

/**
 * Reads the issuer's key set over HTTP: the discovery document, then the address it names.
 *
 * Every address comes from the operator's settings or from the document found there, never from a
 * token. A response is accepted only from the address that was asked, with status 200 and within
 * a size limit.
 */
class SigningKeyFetcher
{
	private const CONNECT_TIMEOUT_SECONDS = 2;
	private const TIMEOUT_SECONDS = 4;
	private const MAX_BYTES = 262144;
	private const MAX_KEYS = 32;

	/** The members of a public key that are kept, by key type. Anything else is dropped. */
	private const KEY_MEMBERS = ['RSA' => ['n', 'e'], 'EC' => ['crv', 'x', 'y']];

	/**
	 * @return array{keys: array<int, array<string, string>>} At least one key
	 * @throws \Exception When the key set cannot be read, or has no key that can be used
	 */
	public function Fetch(): array
	{
		$discoveryUrl = OAuthSettings::DiscoveryUrl();
		$discovery = $this->GetJson($discoveryUrl);

		if (($discovery['issuer'] ?? null) !== VICTUAL_OAUTH_ISSUER)
		{
			throw new \RuntimeException('the discovery document names another issuer than OAUTH_ISSUER');
		}

		$jwksUri = $discovery['jwks_uri'] ?? null;
		$scheme = is_string($jwksUri) ? strtolower((string)parse_url($jwksUri, PHP_URL_SCHEME)) : '';

		if ($scheme !== 'https' && !($scheme === 'http' && strtolower((string)parse_url($discoveryUrl, PHP_URL_SCHEME)) === 'http'))
		{
			throw new \RuntimeException('the discovery document has no jwks_uri that may be used');
		}

		$keys = self::UsableKeys($this->GetJson($jwksUri)['keys'] ?? null);

		if ($keys === [])
		{
			throw new \RuntimeException('the key set has no RS256 or ES256 signing key');
		}

		return ['keys' => $keys];
	}

	/** @return array<int, array<string, string>> The signing keys a token may name, public members only */
	private static function UsableKeys(mixed $keys): array
	{
		$usable = [];

		foreach (is_array($keys) ? array_slice($keys, 0, self::MAX_KEYS) : [] as $key)
		{
			$type = is_array($key) ? ($key['kty'] ?? null) : null;
			$algorithm = is_string($type) ? (AccessTokenValidator::ALGORITHM_OF_KEY_TYPE[$type] ?? null) : null;

			if ($algorithm === null || ($key['use'] ?? 'sig') !== 'sig' || ($key['alg'] ?? $algorithm) !== $algorithm
				|| ($type === 'EC' && ($key['crv'] ?? null) !== 'P-256'))
			{
				continue;
			}

			$kept = ['kty' => $type, 'alg' => $algorithm];

			foreach (['kid', ...self::KEY_MEMBERS[$type]] as $member)
			{
				if (!is_string($key[$member] ?? null) || $key[$member] === '')
				{
					continue 2;
				}

				$kept[$member] = $key[$member];
			}

			$usable[] = $kept;
		}

		return $usable;
	}

	/** @return array<mixed> */
	private function GetJson(string $url): array
	{
		$client = new Client([
			RequestOptions::CONNECT_TIMEOUT => self::CONNECT_TIMEOUT_SECONDS,
			RequestOptions::TIMEOUT => self::TIMEOUT_SECONDS,
			// A redirect could lead anywhere, and the keys have to come from the address asked
			RequestOptions::ALLOW_REDIRECTS => false,
			RequestOptions::HTTP_ERRORS => false,
			// Ends an oversized answer while it arrives, so that it is never held in memory
			RequestOptions::PROGRESS => function ($total, $received)
			{
				if ($received > self::MAX_BYTES)
				{
					throw new \RuntimeException('the answer is larger than ' . self::MAX_BYTES . ' bytes');
				}
			}
		]);

		$response = $client->request('GET', $url, [RequestOptions::HEADERS => ['Accept' => 'application/json']]);

		if ($response->getStatusCode() !== 200)
		{
			throw new \RuntimeException($url . ' answered HTTP ' . $response->getStatusCode());
		}

		$body = (string)$response->getBody();

		if (strlen($body) > self::MAX_BYTES)
		{
			throw new \RuntimeException($url . ' answered more than ' . self::MAX_BYTES . ' bytes');
		}

		$decoded = json_decode($body, true, 16);

		if (!is_array($decoded))
		{
			throw new \RuntimeException($url . ' did not answer a JSON object');
		}

		return $decoded;
	}
}
