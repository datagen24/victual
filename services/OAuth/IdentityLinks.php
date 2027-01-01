<?php

namespace Victual\Services\OAuth;

use Victual\Controllers\Api\EInvalidApiQuery;
use Victual\Controllers\Api\EObjectNotFound;
use Victual\Services\AuthAuditService;
use Victual\Services\BaseService;
use Victual\Services\DatabaseService;
use Victual\Services\SessionService;

/**
 * Which identities of the authorization server are which Victual user (ADR-0067 decision 2).
 *
 * A link is only ever made on purpose, by its user or by an administrator, and changes nothing else
 * about the account. Who may do so is the caller's question. Every change is written to the
 * authentication audit in the same transaction.
 *
 * Raw statements, because a link changes no household data and must not advance the changed time
 * clients poll.
 */
class IdentityLinks extends BaseService
{
	/**
	 * OpenID Connect Core section 2: a subject is at most 255 ASCII characters. Spaces and control
	 * characters are left out, because in a typed subject they are a mistake that cannot be seen.
	 */
	private const SUBJECT_PATTERN = '/^[\x21-\x7e]{1,255}$/D';

	/** @return array<int, array{id: int, issuer: string, subject: string, created_at: string, created_by_user_id: ?int}> Oldest first */
	public function Of(int $userId): array
	{
		return $this->Run('SELECT id, issuer, subject, created_at, created_by_user_id FROM user_identities WHERE user_id = ? ORDER BY id', [$userId])
			->fetchAll(\PDO::FETCH_ASSOC);
	}

	/**
	 * Links a subject of the configured issuer to the user.
	 *
	 * @return bool False when it already was, in which case nothing is changed
	 * @throws IdentityTakenException When it is linked to another user
	 * @throws EObjectNotFound When there is no such user
	 * @throws EInvalidApiQuery When the subject is not one
	 */
	public function Link(int $userId, string $subject, int $actorUserId, ?string $remoteAddress): bool
	{
		if (!preg_match(self::SUBJECT_PATTERN, $subject))
		{
			throw new EInvalidApiQuery('subject must have 1 to 255 ASCII characters and no spaces');
		}

		return DatabaseService::GetInstance()->InTransaction(function () use ($userId, $subject, $actorUserId, $remoteAddress)
		{
			// Serialize this check with service credential issuance, which takes a conflicting lock.
			$this->Run('LOCK TABLE user_identities IN ROW EXCLUSIVE MODE', []);
			if ($this->Run('SELECT 1 FROM victual_auth.service_credentials WHERE issuer = ? AND subject = ?', [VICTUAL_OAUTH_ISSUER, $subject])->fetchColumn())
			{
				throw new EInvalidApiQuery('This identity is reserved for a service');
			}
			// The lock keeps the user until the link is there
			if ($this->Run("SELECT 1 FROM users WHERE id = ? AND kind = 'human' FOR KEY SHARE", [$userId])->fetchColumn() === false)
			{
				throw new EObjectNotFound('User does not exist');
			}

			$linked = $this->Run('INSERT INTO user_identities (issuer, subject, user_id, created_by_user_id) VALUES (?, ?, ?, ?)
				ON CONFLICT (issuer, subject) DO NOTHING', [VICTUAL_OAUTH_ISSUER, $subject, $userId, $actorUserId])->rowCount() === 1;

			if ($linked)
			{
				AuthAuditService::GetInstance()->RecordLinkChange('link', $userId, VICTUAL_OAUTH_ISSUER, $subject, $actorUserId, $remoteAddress);

				return true;
			}

			$owner = $this->Run('SELECT user_id FROM user_identities WHERE issuer = ? AND subject = ?', [VICTUAL_OAUTH_ISSUER, $subject])->fetchColumn();

			return (int)$owner === $userId ? false : throw new IdentityTakenException('This Keycloak account is already linked to another user');
		});
	}

	/**
	 * Removes a link. A token is resolved through it on every request, so the next one is refused.
	 * The sessions opened by signing in with it end too, except the one that makes the change.
	 *
	 * @param string|null $exceptSessionKey The caller's own session
	 * @throws EObjectNotFound When the user has no such link
	 */
	public function Unlink(int $userId, int $identityId, int $actorUserId, ?string $remoteAddress, #[\SensitiveParameter] ?string $exceptSessionKey = null): void
	{
		DatabaseService::GetInstance()->InTransaction(function () use ($userId, $identityId, $actorUserId, $remoteAddress, $exceptSessionKey)
		{
			$removed = $this->Run('DELETE FROM user_identities WHERE id = ? AND user_id = ? RETURNING issuer, subject', [$identityId, $userId])->fetch(\PDO::FETCH_ASSOC);

			if ($removed === false)
			{
				throw new EObjectNotFound('The user has no such link');
			}

			$this->Run('DELETE FROM sessions s USING oauth_sessions o WHERE o.session_id = s.id AND s.user_id = ? AND o.issuer = ? AND o.subject = ? AND s.session_key <> ?',
				[$userId, $removed['issuer'], $removed['subject'], $exceptSessionKey === null ? '' : SessionService::HashKey($exceptSessionKey)]);
			AuthAuditService::GetInstance()->RecordLinkChange('unlink', $userId, $removed['issuer'], $removed['subject'], $actorUserId, $remoteAddress);
		});
	}

	private function Run(string $sql, array $parameters): \PDOStatement
	{
		$statement = DatabaseService::GetInstance()->GetDbConnectionRaw()->prepare($sql);
		$statement->execute($parameters);

		return $statement;
	}
}
