<?php

namespace Victual\Services\OAuth;

/** Reads the issuer's key set over HTTP: the discovery document, then the address it names. */
class SigningKeyFetcher
{
	private const MAX_KEYS = 32;

	/** The members of a public key that are kept, by key type. Anything else is dropped. */
	private const KEY_MEMBERS = ['RSA' => ['n', 'e'], 'EC' => ['crv', 'x', 'y']];

	/**
	 * @return array{keys: array<int, array<string, string>>} At least one key
	 * @throws \Exception When the key set cannot be read, or has no key that can be used
	 */
	public function Fetch(): array
	{
		$http = new ProviderHttp();
		$keys = self::UsableKeys($http->Get(ProviderHttp::Endpoint($http->Discover(), 'jwks_uri'))['keys'] ?? null);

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
			$algorithm = is_string($type) ? (SignedToken::ALGORITHM_OF_KEY_TYPE[$type] ?? null) : null;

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
}
