<?php

namespace Victual\Services\OAuth;

use Victual\Services\BaseService;
use Victual\Services\DatabaseService;

/**
 * Registers MCP clients for anyone who asks, following RFC 7591, within the policy of ADR-0055
 * decision 8: public clients only, safe redirect URIs, known scopes, a limit per hour, and removal
 * of clients nobody signs in with.
 *
 * A client that is registered can do nothing until a user signs in and approves what it asks for.
 * So the policy is there to protect the realm and the slots, not the household's data.
 *
 * Raw statements, because none of this is household data, and it must not advance the changed time
 * clients poll.
 */
class ClientRegistrations extends BaseService
{
	/** For the whole installation, because the application sees only the proxy's address (see LoginThrottleService). */
	public const MAX_PER_HOUR = 10;
	private const MAX_REMOVALS = 10;
	private const MAX_REDIRECT_URIS = 5;
	private const MAX_URI_LENGTH = 500;
	private const MAX_NAME_LENGTH = 200;

	/** The advisory lock for claiming a slot: any number no other lock uses. */
	private const LOCK = 4700005;

	/** The characters of RFC 3986 without "*", which is a wildcard to Keycloak, and without "#", which RFC 6749 section 3.1.2 forbids. */
	private const REDIRECT_URI_PATTERN = '~^(?:https://[A-Za-z0-9.-]+|http://(?:localhost|127\.0\.0\.1|\[::1\]))(?::[0-9]{1,5})?/[A-Za-z0-9._\~:/?\[\]@!$&\'()+,;=%-]*$~D';

	/** Scopes a client may name. The ones that are not Victual's are the authorization server's own and confer nothing here. */
	private const KNOWN_SCOPES = [...KeycloakClients::OPTIONAL_SCOPES, 'openid', 'profile', 'email'];

	/** A client is removed when nobody used it within an hour, or when nobody is left who may. */
	private const REMOVABLE = "freed_at IS NULL AND (
		(first_used_at IS NULL AND created_at < now() - interval '1 hour')
		OR (first_used_at IS NOT NULL AND NOT EXISTS (SELECT 1 FROM oauth_grants g WHERE g.oauth_client_id = oauth_clients.id AND g.revoked_at IS NULL)))";

	/** Replaced by a test. */
	public KeycloakClients $Keycloak;

	public function __construct()
	{
		parent::__construct();
		$this->Keycloak = new KeycloakClients(new ProviderHttp());
	}

	/**
	 * Registers a client.
	 *
	 * @param mixed $metadata The request's decoded JSON (RFC 7591 section 2)
	 * @return array<string, mixed> What to answer (section 3.2.1)
	 * @throws RegistrationRefusedException
	 */
	public function Register(mixed $metadata): array
	{
		[$redirectUris, $name] = self::Accepted($metadata);

		// Before anything is asked of Keycloak, so that a flood of requests stops here
		$this->CheckLimit();
		$this->RemoveUnused();

		$clientId = 'mcp-' . bin2hex(random_bytes(12));
		$slot = $this->Claim($clientId, $name, $redirectUris);

		try
		{
			$token = $this->Keycloak->Create($clientId, $redirectUris, $slot);
			$stored = RegistrationTokenCipher::Encrypt($token, $clientId);
			DatabaseService::GetInstance()->InTransaction(fn () => $this->RunCredential('UPDATE oauth_clients SET registration_token = ? WHERE client_id = ?', [$stored, $clientId]));
		}
		catch (\Exception $ex)
		{
			// A lost response can leave a live client in Keycloak. Its slot stays reserved
			// without accepting tokens until Remove() confirms the client is gone.
			if ($ex instanceof ClientNotCreatedException)
			{
				$this->Free($clientId);
			}

			error_log('Victual: the client ' . $clientId . ' could not be registered: ' . $ex->getMessage() . '. If Keycloak has a client of that name, delete it there');

			throw new RegistrationRefusedException('server_error', 'The client could not be registered at the authorization server', 502);
		}

		return array_filter(['client_id' => $clientId, 'client_id_issued_at' => time(), 'client_name' => $name], fn ($value) => $value !== null) + [
			'redirect_uris' => $redirectUris,
			'grant_types' => ['authorization_code', 'refresh_token'],
			'response_types' => ['code'],
			'token_endpoint_auth_method' => 'none',
			'scope' => implode(' ', KeycloakClients::OPTIONAL_SCOPES)
		];
	}

	/**
	 * Removes the clients that are due, at Keycloak and here. Runs at the start of each registration,
	 * so it needs no schedule. What cannot be removed is tried again next time.
	 *
	 * @param int|null $id Only this client, if it is due
	 */
	public function RemoveUnused(?int $id = null): void
	{
		// In no fixed order, so that clients which cannot be removed do not hold up the others
		$due = $this->Run('SELECT id, client_id FROM oauth_clients WHERE ' . self::REMOVABLE . ' AND id = coalesce(?::INTEGER, id)
			ORDER BY random() LIMIT ' . self::MAX_REMOVALS, [$id])->fetchAll(\PDO::FETCH_ASSOC);

		foreach ($due as $client)
		{
			try
			{
				DatabaseService::GetInstance()->InTransaction(fn () => $this->Remove((int)$client['id']));
			}
			catch (\Exception $ex)
			{
				error_log('Victual: the client ' . $client['client_id'] . ' could not be removed from Keycloak, so it keeps its slot: ' . $ex->getMessage() . '. Deleting it in Keycloak frees the slot too');

				// Without an answer there is no point in asking for the next one, each at the cost of a timeout
				if ($ex->getCode() === 0)
				{
					return;
				}
			}
		}

		// A freed row matters while its slot is in quarantine, and to a grant that names it
		$this->Write("DELETE FROM oauth_clients c WHERE freed_at < now() - interval '1 day' AND NOT EXISTS (SELECT 1 FROM oauth_grants g WHERE g.oauth_client_id = c.id)", []);
	}

	/**
	 * Removes one client if it is still due and nobody else is removing it. The row stays locked while
	 * Keycloak is asked, because KeycloakClients::Delete() can register the client again for a moment,
	 * which has to be over before anyone frees its slot.
	 */
	private function Remove(int $id): void
	{
		// Recheck eligibility in a new statement after locking. Another user's first
		// grant may have committed since the query that selected this client.
		if (!$this->Run('SELECT 1 FROM oauth_clients WHERE id = ? FOR UPDATE SKIP LOCKED', [$id])->fetchColumn())
		{
			return;
		}

		$client = $this->RunCredential('SELECT client_id, slot, registration_token, array_to_json(redirect_uris) AS redirect_uris FROM oauth_clients
			WHERE id = ? AND ' . self::REMOVABLE, [$id])->fetch(\PDO::FETCH_ASSOC);

		if ($client === false)
		{
			return;
		}

		// An interrupted registration needs the same absence check as an unreadable token.
		$token = $client['registration_token'] === null ? null : RegistrationTokenCipher::Decrypt($client['registration_token'], $client['client_id']);
		$this->Keycloak->Delete($client['client_id'], $token, json_decode($client['redirect_uris'], true), $client['slot']);
		$this->Free($client['client_id']);
	}

	/**
	 * Checks the request against the policy.
	 *
	 * @return array{0: string[], 1: ?string} The redirect URIs and the client's name
	 * @throws RegistrationRefusedException
	 */
	private static function Accepted(mixed $metadata): array
	{
		if (!is_array($metadata))
		{
			throw new RegistrationRefusedException('invalid_client_metadata', 'The request body has to be a JSON object');
		}

		$uris = $metadata['redirect_uris'] ?? null;

		if (!is_array($uris) || !array_is_list($uris) || count($uris) < 1 || count($uris) > self::MAX_REDIRECT_URIS)
		{
			throw new RegistrationRefusedException('invalid_redirect_uri', 'redirect_uris has to list 1 to ' . self::MAX_REDIRECT_URIS . ' addresses');
		}

		foreach ($uris as $uri)
		{
			if (!is_string($uri) || strlen($uri) > self::MAX_URI_LENGTH || !preg_match(self::REDIRECT_URI_PATTERN, $uri))
			{
				throw new RegistrationRefusedException('invalid_redirect_uri', 'Each redirect URI has to be an https address, or an http address of localhost, 127.0.0.1 or [::1], with a path and without a wildcard or fragment');
			}
		}

		// RFC 7591 lets the server choose, so a client that names no method becomes a public one
		if (($metadata['token_endpoint_auth_method'] ?? 'none') !== 'none')
		{
			throw new RegistrationRefusedException('invalid_client_metadata', 'Only public clients are registered: token_endpoint_auth_method has to be none');
		}

		self::CheckValues('grant_types', $metadata['grant_types'] ?? ['authorization_code'], ['authorization_code', 'refresh_token'], 'authorization_code');
		self::CheckValues('response_types', $metadata['response_types'] ?? ['code'], ['code'], 'code');

		$scope = $metadata['scope'] ?? '';
		// The grant scope of a client that is gone is refused here, before it takes a slot, because
		// Keycloak would refuse the sign-in. An app that was disconnected can still ask for it.
		self::CheckValues('scope', is_string($scope) ? preg_split('/ +/', $scope, -1, PREG_SPLIT_NO_EMPTY) : null, self::KNOWN_SCOPES);

		$name = $metadata['client_name'] ?? null;

		if ($name !== null && (!is_string($name) || !mb_check_encoding($name, 'UTF-8')))
		{
			throw new RegistrationRefusedException('invalid_client_metadata', 'client_name has to be text');
		}

		// Shown to people, so nothing in it may be invisible or change the direction of the text
		$name = mb_substr(trim(preg_replace('/[\p{C}\p{Z}]+/u', ' ', $name ?? '')), 0, self::MAX_NAME_LENGTH);

		return [$uris, $name === '' ? null : $name];
	}

	/** @param string[] $allowed */
	private static function CheckValues(string $name, mixed $values, array $allowed, ?string $required = null): void
	{
		if (!is_array($values) || array_filter($values, fn ($value) => !in_array($value, $allowed, true)) !== [] || ($required !== null && !in_array($required, $values, true)))
		{
			throw new RegistrationRefusedException('invalid_client_metadata', $name . ' may hold only ' . implode(', ', $allowed) . ($required === null || count($allowed) === 1 ? '' : ', and has to hold ' . $required));
		}
	}

	/** Counts every registration that got as far as a slot, whether or not Keycloak then accepted it. */
	private function CheckLimit(): void
	{
		$recent = $this->Run("SELECT count(*) AS number, ceil(extract(epoch FROM min(created_at) + interval '1 hour' - clock_timestamp()))::INTEGER AS seconds
			FROM oauth_clients WHERE created_at > clock_timestamp() - interval '1 hour'", [])->fetch(\PDO::FETCH_ASSOC);

		if ((int)$recent['number'] >= self::MAX_PER_HOUR)
		{
			throw new RegistrationRefusedException('temporarily_unavailable', 'Too many clients were registered within the last hour', 429, max(1, (int)$recent['seconds']));
		}
	}

	/**
	 * Takes the first slot that is neither held nor in quarantine. One request at a time, so that the
	 * limit is exact; the partial unique index would keep a slot from being shared without the lock too.
	 */
	private function Claim(string $clientId, ?string $name, array $redirectUris): string
	{
		return DatabaseService::GetInstance()->InTransaction(function () use ($clientId, $name, $redirectUris)
		{
			$this->Run('SELECT pg_advisory_xact_lock(?)', [self::LOCK]);
			$this->CheckLimit();

			$busy = $this->Run('SELECT slot FROM oauth_clients WHERE freed_at IS NULL OR freed_at > clock_timestamp() - make_interval(secs => ?)',
				[KeycloakClients::SLOT_QUARANTINE_SECONDS])->fetchAll(\PDO::FETCH_COLUMN);
			$slot = array_values(array_diff(KeycloakClients::Slots(), $busy))[0]
				?? throw new RegistrationRefusedException('temporarily_unavailable', 'As many clients are registered as this installation allows. Remove one on the Connected apps page', 503);

			$this->Run('INSERT INTO oauth_clients (client_id, slot, name, redirect_uris, scopes, created_at)
				VALUES (?, ?, ?, ARRAY(SELECT json_array_elements_text(?::JSON)), ARRAY(SELECT json_array_elements_text(?::JSON)), clock_timestamp())', [
				// All bundles, whatever the client named: it registers with the scope of its first
				// request, and could never step up if that were the limit. The user decides.
				$clientId, $slot, $name, json_encode($redirectUris), json_encode(KeycloakClients::OPTIONAL_SCOPES)
			]);

			return $slot;
		});
	}

	/** Gives the slot back, into its quarantine. */
	private function Free(string $clientId): void
	{
		$this->Write('UPDATE oauth_clients SET freed_at = clock_timestamp(), registration_token = NULL WHERE client_id = ? AND freed_at IS NULL', [$clientId]);
	}

	/** Runs one write in the open transaction, or in one of its own (ADR-0062 decision 2). */
	private function Write(string $sql, #[\SensitiveParameter] array $parameters): \PDOStatement
	{
		return DatabaseService::GetInstance()->InTransaction(fn () => $this->Run($sql, $parameters));
	}

	/** Runs a statement that reads or writes a registration token, which no trace may show (ADR-0062 decision 5). */
	private function RunCredential(string $sql, #[\SensitiveParameter] array $parameters): \PDOStatement
	{
		return DatabaseService::GetInstance()->RunCredentialWork(fn () => $this->Run($sql, $parameters));
	}

	private function Run(string $sql, #[\SensitiveParameter] array $parameters): \PDOStatement
	{
		$statement = DatabaseService::GetInstance()->GetDbConnectionRaw()->prepare($sql);
		$statement->execute($parameters);

		return $statement;
	}
}
