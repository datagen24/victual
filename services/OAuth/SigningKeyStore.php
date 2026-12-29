<?php

namespace Victual\Services\OAuth;

use Victual\Services\BaseService;
use Victual\Services\DatabaseService;

/**
 * The issuer's signing keys, cached in oauth_signing_keys so that every replica shares them and
 * tokens keep validating while the issuer cannot be reached (ADR-0067 decision 9).
 *
 * A token that names an unknown key causes a fetch, because keys rotate, but at most one a minute
 * for the whole installation: a row lock makes concurrent requests wait for one fetch, and the
 * time of the last attempt counts whether it succeeded or not. A set older than an hour is also
 * fetched again, so that a key the issuer withdrew stops working. If that fails, the old set
 * stays in use, but a key it does not have cannot be judged until a fetch succeeds.
 */
class SigningKeyStore extends BaseService
{
	private const MIN_SECONDS_BETWEEN_FETCHES = 60;
	private const MAX_AGE_SECONDS = 3600;

	/** Longer than the two requests of one fetch may take, so that a waiting request sees its result. */
	private const LOCK_TIMEOUT = '10s';
	private const LOCK_NOT_AVAILABLE = '55P03';

	/** Replaced by a test. */
	public SigningKeyFetcher $Fetcher;

	public function __construct()
	{
		parent::__construct();
		$this->Fetcher = new SigningKeyFetcher();
	}

	/**
	 * The public key with the given id as a JWK, or null when the issuer does not have it.
	 *
	 * @return array<string, string>|null
	 * @throws SigningKeysUnavailableException When the key is not cached and the issuer could not be asked for it
	 */
	public function FindKey(string $keyId): ?array
	{
		$row = $this->Row();

		if (self::MayFetch($row) && (self::KeyIn($row, $keyId) === null || $row['age'] > self::MAX_AGE_SECONDS))
		{
			$row = $this->Refresh($keyId, $row);
		}

		$key = self::KeyIn($row, $keyId);

		// A fetch that is still due did not happen: another request held the row for too long
		if ($key === null && (self::MayFetch($row) || $row['last_fetch_failed']))
		{
			throw new SigningKeysUnavailableException('The signing keys of the authorization server could not be read');
		}

		return $key;
	}

	/**
	 * Fetches the key set under the row's lock, unless another request did while this one waited.
	 *
	 * @return array<string, mixed>|null The row as it is afterwards
	 */
	private function Refresh(string $keyId, ?array $known): ?array
	{
		$pdo = DatabaseService::GetInstance()->GetDbConnectionRaw();

		try
		{
			return DatabaseService::GetInstance()->InTransaction(function () use ($pdo, $keyId, $known)
			{
				$pdo->exec("SET LOCAL lock_timeout = '" . self::LOCK_TIMEOUT . "'");
				$pdo->prepare("INSERT INTO oauth_signing_keys (issuer, attempted_at) VALUES (?, '-infinity') ON CONFLICT (issuer) DO NOTHING")
					->execute([VICTUAL_OAUTH_ISSUER]);

				// A known key is only being renewed, so a request that finds the row locked uses
				// what it has. One that needs the new set waits for it.
				$row = $this->Row(self::KeyIn($known, $keyId) === null ? ' FOR UPDATE' : ' FOR UPDATE SKIP LOCKED');

				if ($row === null)
				{
					return $known;
				}

				if (!self::MayFetch($row))
				{
					return $row;
				}

				$this->Store($pdo, $this->FetchOrNull());

				return $this->Row();
			});
		}
		catch (\PDOException $ex)
		{
			if ($ex->getCode() !== self::LOCK_NOT_AVAILABLE)
			{
				throw $ex;
			}

			return $known;
		}
	}

	private function FetchOrNull(): ?array
	{
		try
		{
			return $this->Fetcher->Fetch();
		}
		catch (\Throwable $ex)
		{
			// At most once a minute, like the fetch
			error_log('Victual: the signing keys of ' . VICTUAL_OAUTH_ISSUER . ' could not be read: ' . $ex->getMessage());

			return null;
		}
	}

	/** Records the attempt, and the key set when there is one. The time is the statement's, because the fetch took some. After a success the two times are equal, which Row() relies on. */
	private function Store(\PDO $pdo, ?array $keySet): void
	{
		if ($keySet === null)
		{
			$pdo->prepare('UPDATE oauth_signing_keys SET attempted_at = statement_timestamp() WHERE issuer = ?')->execute([VICTUAL_OAUTH_ISSUER]);

			return;
		}

		$pdo->prepare('UPDATE oauth_signing_keys SET key_set = ?::jsonb, fetched_at = statement_timestamp(), attempted_at = statement_timestamp() WHERE issuer = ?')
			->execute([json_encode($keySet, JSON_THROW_ON_ERROR), VICTUAL_OAUTH_ISSUER]);
	}

	/** @return array{key_set: ?string, age: ?float, since_attempt: ?float, last_fetch_failed: bool}|null */
	private function Row(string $lock = ''): ?array
	{
		$statement = DatabaseService::GetInstance()->GetDbConnectionRaw()->prepare("SELECT key_set,
				EXTRACT(EPOCH FROM clock_timestamp() - fetched_at)::float AS age,
				CASE WHEN isfinite(attempted_at) THEN EXTRACT(EPOCH FROM clock_timestamp() - attempted_at)::float END AS since_attempt,
				fetched_at IS NULL OR attempted_at > fetched_at AS last_fetch_failed
			FROM oauth_signing_keys WHERE issuer = ?" . $lock);
		$statement->execute([VICTUAL_OAUTH_ISSUER]);

		return $statement->fetch(\PDO::FETCH_ASSOC) ?: null;
	}

	private static function MayFetch(?array $row): bool
	{
		return $row === null || $row['since_attempt'] === null || $row['since_attempt'] > self::MIN_SECONDS_BETWEEN_FETCHES;
	}

	/** @return array<string, string>|null */
	private static function KeyIn(?array $row, string $keyId): ?array
	{
		foreach (json_decode($row['key_set'] ?? '{}', true)['keys'] ?? [] as $key)
		{
			if ($key['kid'] === $keyId)
			{
				return $key;
			}
		}

		return null;
	}
}
