<?php

namespace Victual\Services;

use Victual\Services\OAuth\AccessToken;
use Victual\Services\OAuth\ActingGrant;

/**
 * The history of authentication events (ADR-0067 decision 8), in victual_auth.auth_audit.
 *
 * Append-only: the application's database login may insert and read, and only bin/victual-migrate
 * deletes, once a row is older than AUTH_AUDIT_RETENTION_DAYS. Raw statements, because a write here
 * changes no household data and must not advance the changed time clients poll.
 */
class AuthAuditService extends BaseService
{
	public const MAX_LIMIT = 500;
	private const DEFAULT_LIMIT = 100;

	/**
	 * Records the first use of an exchanged token. Its later requests find the row and write nothing,
	 * so one token is one row. Looked up before the insert, because a conflicting insert still takes
	 * a number from the sequence.
	 */
	public function RecordTokenExchange(AccessToken $token, ActingGrant $grant, ?string $remoteAddress): void
	{
		$this->Run("INSERT INTO victual_auth.auth_audit (event, user_id, issuer, subject, client_id, exchanger, grant_id, attribution_source, act_subject, token_id, remote_address)
			SELECT 'token_exchange_used', ?, ?, ?, ?, ?, ?, 'azp', ?, ?, ?
			WHERE NOT EXISTS (SELECT 1 FROM victual_auth.auth_audit WHERE token_id = ?)
			ON CONFLICT (token_id) DO NOTHING", [
			$grant->UserId, VICTUAL_OAUTH_ISSUER, $token->Subject, $grant->ClientId, $token->Exchanger, $grant->GrantId, $token->ActSubject, $token->Id,
			filter_var($remoteAddress, FILTER_VALIDATE_IP) ?: null, $token->Id
		]);
	}

	/**
	 * Records that an account link was made or removed, and by whom. Called in the transaction of
	 * the change, so that neither is there without the other.
	 *
	 * @param string $event 'link' or 'unlink'
	 */
	public function RecordLinkChange(string $event, int $userId, string $issuer, string $subject, int $actorUserId, ?string $remoteAddress): void
	{
		$this->Run('INSERT INTO victual_auth.auth_audit (event, user_id, issuer, subject, actor_user_id, remote_address) VALUES (?, ?, ?, ?, ?, ?)', [
			$event, $userId, $issuer, $subject, $actorUserId, filter_var($remoteAddress, FILTER_VALIDATE_IP) ?: null
		]);
	}

	/**
	 * Records that somebody signed in to the browser through the issuer, or was refused.
	 *
	 * @param int|null $userId Null when the subject is linked to nobody, which is a refusal
	 * @param string|null $refusal Why, or null when they were let in
	 */
	public function RecordProviderLogin(?int $userId, string $issuer, string $subject, ?string $refusal, ?string $remoteAddress): void
	{
		$this->Run('INSERT INTO victual_auth.auth_audit (event, user_id, issuer, subject, reason, remote_address) VALUES (?, ?, ?, ?, ?, ?)', [
			$refusal === null ? 'provider_login' : 'provider_login_refused', $userId, $issuer, $subject, $refusal, filter_var($remoteAddress, FILTER_VALIDATE_IP) ?: null
		]);
	}

	/**
	 * Rows newest first.
	 *
	 * @param mixed $limit How many, 1 to MAX_LIMIT, or null for the default
	 * @param mixed $before Only rows with a lower id than this, or null for the newest
	 * @throws \Exception When either is not a number in range
	 */
	public function GetEvents(mixed $limit, mixed $before): array
	{
		$limit = self::Number($limit ?? self::DEFAULT_LIMIT, 'limit', self::MAX_LIMIT);
		$before = $before === null ? null : self::Number($before, 'before', PHP_INT_MAX);

		return $this->Run('SELECT id, occurred_at, event, user_id, issuer, subject, actor_user_id, client_id, exchanger, grant_id,
				attribution_source, act_subject, token_id, reason, host(remote_address) AS remote_address
			FROM victual_auth.auth_audit WHERE id < coalesce(?::BIGINT, 9223372036854775807) ORDER BY id DESC LIMIT ?', [$before, $limit])->fetchAll(\PDO::FETCH_ASSOC);
	}

	/**
	 * Deletes the rows past their retention and returns how many. Does nothing as any role but the
	 * migrating one: the application's login may run a migration that has nothing to apply, and
	 * may not delete.
	 */
	public function PurgeExpired(): int
	{
		if (!$this->Run("SELECT has_function_privilege('victual_auth.purge_auth_audit(integer)', 'EXECUTE')", [])->fetchColumn())
		{
			return 0;
		}

		return (int)$this->Run('SELECT victual_auth.purge_auth_audit(?)', [(int)VICTUAL_AUTH_AUDIT_RETENTION_DAYS])->fetchColumn();
	}

	private static function Number(mixed $value, string $name, int $max): int
	{
		$number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $max]]);

		return $number === false ? throw new \Exception("$name must be a whole number from 1 to $max") : $number;
	}

	private function Run(string $sql, array $parameters): \PDOStatement
	{
		$statement = DatabaseService::GetInstance()->GetDbConnectionRaw()->prepare($sql);
		$statement->execute($parameters);

		return $statement;
	}
}
