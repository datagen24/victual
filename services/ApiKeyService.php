<?php

namespace Victual\Services;

use Victual\Controllers\Api\EInvalidApiQuery;
use Victual\Services\Time\Instant;

/**
 * Manages API keys: creation, validation and lookup, including the special purpose
 * key used for the iCal calendar sharing URL.
 */
class ApiKeyService extends BaseService
{
	/**
	 * API key types: "default" for regular user-created keys, the special purpose
	 * type for the anonymously accessible calendar iCal export URL.
	 */
	const API_KEY_TYPE_DEFAULT = 'default';

	/**
	 * A key for the MCP sidecar (issue #208, docs/mcp-interface-spec.md §4.2). In every
	 * respect but its type it is a regular key: issued by a user from the manage-keys
	 * screen, stored as a hash, given a finite expiry, accepted in the API key header and
	 * acting as its owner. The type exists so that MCP access is granted and revoked on its
	 * own - delete the MCP keys and the assistant is out, without touching the keys other
	 * clients use - and so that a request can insist on it (see EXPECTED_KEY_TYPE_HEADER).
	 */
	const API_KEY_TYPE_MCP = 'mcp';
	const API_KEY_TYPE_LABEL_WORKER = 'label-worker';
	const API_KEY_TYPE_LABEL_VERIFIER = 'label-verifier';

	/**
	 * The renderer's credential, and the answer to ADR-0021 question 1 / plan 27 question 8.
	 *
	 * A renderer may read its assigned inputs and upload its own result and **may not claim a
	 * print attempt**. That is two authorities at two granularities, so it is answered with
	 * two mechanisms that already exist rather than with a new one: the **key type** scopes
	 * which routes the credential is accepted on at all, exactly as the worker type and the
	 * calendar type are scoped, and the **generation token** the claim hands back is the
	 * per-resource grant - it names one render request, one generation, and expires with the
	 * lease. Nothing a renderer holds addresses a printer, and no route it can reach opens an
	 * attempt.
	 */
	const API_KEY_TYPE_LABEL_RENDERER = 'label-renderer';
	const API_KEY_TYPE_SPECIAL_PURPOSE_CALENDAR_ICAL = 'special-purpose-calendar-ical';

	/** Frozen calendar operations and the event reads each permits, shared with the access explanation. */
	public const CALENDAR_EVENT_READS = "(VALUES
		('CALENDAR_VIEW', 'CALENDAR_VIEW'),
		('STOCK_VIEW', 'STOCK_ENTRIES_READ'),
		('STOCK_VIEW', 'PRODUCTS_READ'),
		('MEALPLAN_VIEW', 'MEAL_PLAN_ENTRIES_READ'),
		('MEALPLAN_VIEW', 'MEAL_PLAN_SECTIONS_READ'),
		('MEALPLAN_VIEW', 'RECIPES_READ'),
		('BATTERIES_VIEW', 'BATTERIES_READ'),
		('CHORES_VIEW', 'CHORES_READ'),
		('TASKS_VIEW', 'TASKS_READ')
	)";

	/** All static service keys use their pinned version. Rotation can still accept an expired backing key. */
	public const ACTIVE_SERVICE_PIN = "
		JOIN victual_auth.service_credentials sc ON sc.api_key_id = k.id AND sc.revoked_at IS NULL
		JOIN victual_auth.service_accounts sa ON sa.id = sc.service_account_id AND sa.revoked_at IS NULL
		JOIN victual_auth.api_key_types t ON t.key_type = k.key_type AND t.class = 'special' AND t.package = sc.package
		JOIN victual_auth.package_versions p ON p.package = sc.package AND p.version = sc.version
			AND NOT EXISTS (SELECT FROM victual_auth.retired_package_versions r WHERE r.package = p.package AND r.version = p.version)
	";

	/**
	 * The types a person issues for themselves from the manage-keys screen, and so the types
	 * accepted in the API key header on ordinary API routes. Each gets a finite expiry and
	 * can be rotated; none can be read back once created.
	 */
	const USER_ISSUED_KEY_TYPES = [self::API_KEY_TYPE_DEFAULT, self::API_KEY_TYPE_MCP];

	/** For a label key, user_id records the provisioner and grants no control over the key. */
	const USER_MANAGED_KEY_TYPES = [...self::USER_ISSUED_KEY_TYPES, self::API_KEY_TYPE_SPECIAL_PURPOSE_CALENDAR_ICAL];

	/**
	 * A request header naming the one key type the caller's key must have. Optional: a
	 * request without it is matched against every USER_ISSUED_KEY_TYPES type, as before.
	 *
	 * It exists for the MCP sidecar, which sends `mcp` on every call it forwards. The key a
	 * client hands the sidecar is forwarded unchanged (spec §2), so without this a regular
	 * key would work through the sidecar exactly as an MCP key does, and "MCP access is
	 * granted and revoked independently" (§4.2) would hold only by convention. With it, only
	 * an MCP key passes on that path. It narrows and never widens: a value outside
	 * USER_ISSUED_KEY_TYPES matches nothing, so it cannot be used to reach the calendar or
	 * label credential types from the header.
	 */
	const EXPECTED_KEY_TYPE_HEADER = 'VICTUAL-API-KEY-TYPE';

	/**
	 * The key row that authenticated the current request, when one did. Null for a session,
	 * a reverse-proxy identity, or the modes that run without authentication. Read by the
	 * read-only refusal in BaseAuthMiddleware and by GET /api/user/capabilities.
	 */
	private $ActingApiKey = null;

	/**
	 * The value stored in api_keys.api_key for a key of the given type.
	 *
	 * A regular key is stored as its SHA-256 hash, so that a copy of the database is not a
	 * set of live credentials (plan 11, question 4). Clients keep sending the same string;
	 * only what is on disk changed, in migration 0264.
	 *
	 * SHA-256 rather than password_hash(): a key is looked up *by value* on every
	 * authenticated request, which salted bcrypt cannot do without scanning the table, and
	 * these are 50 characters of random alphabet - roughly 250 bits of entropy. Brute force
	 * is not the threat model; a leaked table is, and an unsalted hash of a high-entropy
	 * secret is exactly right for that.
	 *
	 * **A special-purpose calendar key is stored as issued, deliberately.** The application
	 * has to hand its URL back to whoever asks for the sharing link, and it cannot do that
	 * from a hash; regenerating the key instead would break every calendar application
	 * already subscribed. The exposure is bounded and is not the API - such a key is
	 * accepted on the calendar-ical route only, and only for its own key_type - so what a
	 * leaked table yields is the household's calendar rather than an account.
	 */
	public static function StoredValueOf(string $apiKey, string $keyType): string
	{
		return $keyType === self::API_KEY_TYPE_SPECIAL_PURPOSE_CALENDAR_ICAL ? $apiKey : self::HashKey($apiKey);
	}

	/**
	 * The SHA-256 hash of a key, as stored.
	 */
	public static function HashKey(string $apiKey): string
	{
		return hash('sha256', $apiKey);
	}

	/**
	 * The last four characters of a key, kept so that the manage-keys screen can still tell
	 * two keys apart once neither can be read back.
	 */
	public static function HintFor(string $apiKey): string
	{
		return substr($apiKey, -4);
	}

	/**
	 * Creates a random key after the controller checks the selected grants.
	 *
	 * A regular or MCP key gets a real, finite expiry: $lifetimeDays when
	 * given, clamped to VICTUAL_API_KEY_MAX_LIFETIME_DAYS, or that maximum when omitted
	 * (issue #130, sweep S11's expiry half). Every other key type keeps the year-2999
	 * expiry this always set - the calendar sharing key and the label worker/verifier/
	 * renderer credentials each already have their own expiry and rotation story (the
	 * latter through ADR-0019's paired rotation, in LabelWorkerCredentialService, which
	 * writes api_keys directly and never calls this method) and are untouched by it.
	 *
	 * @param int|null $lifetimeDays User-issued keys only. Null means the configured maximum.
	 * @param int|null $ownerId Row owner. Null means the current user.
	 * @param int[]|null $permissionIds Direct grants. Null keeps the owner's full permissions.
	 * @return string The newly generated API key
	 */
	public function CreateApiKey(string $keyType = self::API_KEY_TYPE_DEFAULT, ?string $description = null, ?int $lifetimeDays = null, ?int $rotatedFromId = null, ?int $ownerId = null, bool $readOnly = false, ?array $permissionIds = null)
	{
		if ($permissionIds === [] || ($permissionIds !== null && !in_array($keyType, self::USER_ISSUED_KEY_TYPES, true)))
		{
			throw new \InvalidArgumentException('A scope requires a regular or MCP key and at least one permission');
		}

		return DatabaseService::GetInstance()->InTransaction(fn () =>
			$this->IssueKey($keyType, $description, $lifetimeDays, $rotatedFromId, $ownerId ?? VICTUAL_USER_ID, $readOnly, $permissionIds)[0]
		);
	}

	/** @return array{0:string,1:int} One-time plaintext and row id. Caller owns the transaction. */
	private function IssueKey(string $keyType, ?string $description, ?int $lifetimeDays, ?int $rotatedFromId, int $ownerId, bool $readOnly, ?array $permissionIds): array
	{
		$db = DatabaseService::GetInstance();
		$newApiKey = $this->GenerateKey();
		$keyId = (int)$db->ExecuteCredentialStatement(
			'INSERT INTO api_keys (api_key, key_hint, user_id, expires, key_type, description, rotated_from_id, read_only, scoped)
			 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?) RETURNING id',
			[
				self::StoredValueOf($newApiKey, $keyType),
				self::HintFor($newApiKey),
				$ownerId,
				$this->ExpiryFor($keyType, $lifetimeDays),
				$keyType,
				$description,
				$rotatedFromId,
				$readOnly ? 1 : 0,
				$permissionIds === null ? 0 : 1
			]
		)->fetchColumn();

		if ($permissionIds !== null && $permissionIds !== [])
		{
			$db->ExecuteCredentialStatement(
				'INSERT INTO api_key_permissions (api_key_id, permission_id)
				 SELECT DISTINCT CAST(? AS INTEGER), value::INTEGER FROM jsonb_array_elements_text(CAST(? AS JSONB))',
				[$keyId, json_encode(array_values($permissionIds), JSON_THROW_ON_ERROR)]
			);
		}

		return [$newApiKey, $keyId];
	}

	/**
	 * The `expires` value a newly created key of the given type gets.
	 */
	private function ExpiryFor(string $keyType, ?int $lifetimeDays): string
	{
		if (!in_array($keyType, self::USER_ISSUED_KEY_TYPES, true))
		{
			return Instant::NEVER;
		}

		$maxDays = max(1, (int)VICTUAL_API_KEY_MAX_LIFETIME_DAYS);
		$days = $lifetimeDays === null ? $maxDays : max(1, min($lifetimeDays, $maxDays));

		// Days on the configured zone's calendar, as before; the instant is what is stored.
		return Instant::ToWire(new \DateTimeImmutable("+{$days} days"));
	}

	/**
	 * Rotates a regular API key: creates a successor of the same type and description,
	 * carrying a fresh random value, a fresh expiry and a link back to the key it
	 * replaces, and returns its plaintext and row id.
	 *
	 * Create-a-successor-then-retire (issue #130): this does not touch the predecessor at
	 * all. It keeps authenticating exactly as before, so a client can be switched over to
	 * the successor with no gap; retiring the predecessor is the caller's own, separate,
	 * explicit act (deleting it, the existing DELETE /api/objects/api_keys/{id} - every
	 * key is retired that way), never a side effect of rotating.
	 *
	 * An MCP key rotates the same way, and its successor keeps the predecessor's read-only
	 * flag: rotating a key must not be a way to widen what it may do.
	 *
	 * Restricted to USER_ISSUED_KEY_TYPES on purpose: the special-purpose key types each
	 * have their own rotation story already (ADR-0019's paired rotation for label
	 * credentials; the calendar key is meant to be long-lived and handed out as a URL) and
	 * this must not regress them by offering a second, conflicting one.
	 *
	 * The successor is owned by the predecessor's own user, not by whoever is calling.
	 * OpenApiController::RotateApiKey() lets an admin rotate a key that belongs to someone
	 * else (the same rule DeleteObject already applies to api_keys), and CreateApiKey()
	 * otherwise always writes the *current* user as owner - passing that through here
	 * unexamined would have handed the admin a row that authenticates as the admin, not as
	 * the household member whose key it is meant to replace.
	 *
	 * @return array{0:string,1:int} [the successor's plaintext key, its row id]
	 */
	public function RotateApiKey(int $apiKeyId, ?int $lifetimeDays = null): array
	{
		return $this->IssueSuccessor($apiKeyId, $lifetimeDays, false, null);
	}

	/** Change permissions by revoking the predecessor in the transaction that issues its replacement. */
	public function ReplaceApiKey(int $apiKeyId, ?array $permissionIds, ?int $lifetimeDays = null): array
	{
		if ($permissionIds === [])
		{
			throw new \InvalidArgumentException('A scope requires at least one permission');
		}

		return $this->IssueSuccessor($apiKeyId, $lifetimeDays, true, $permissionIds);
	}

	private function IssueSuccessor(int $apiKeyId, ?int $lifetimeDays, bool $replace, ?array $permissionIds): array
	{
		$db = DatabaseService::GetInstance();
		return $db->InTransaction(function () use ($db, $apiKeyId, $lifetimeDays, $replace, $permissionIds) {
			$key = $db->ExecuteCredentialStatement(
				'SELECT key_type, description, user_id, read_only, scoped FROM api_keys WHERE id = ? FOR UPDATE',
				[$apiKeyId]
			)->fetch(\PDO::FETCH_OBJ);
			if (!$key || !in_array($key->key_type, self::USER_ISSUED_KEY_TYPES, true))
			{
				throw new \InvalidArgumentException('Only a regular or MCP API key can be rotated');
			}

			// Rotation must preserve even a scoped key whose last grant disappeared.
			if (!$replace && (int)$key->scoped === 1)
			{
				$permissionIds = $this->KeyPermissionIds($apiKeyId);
			}

			$successor = $this->IssueKey($key->key_type, $key->description, $lifetimeDays, $replace ? null : $apiKeyId,
				(int)$key->user_id, (bool)$key->read_only, $permissionIds);
			if ($replace)
			{
				$db->ExecuteCredentialStatement('DELETE FROM api_keys WHERE id = ?', [$apiKeyId]);
			}

			return $successor;
		});
	}

	/** @return int[] Direct selections for the editor and rotation, before hierarchy expansion. */
	public function KeyPermissionIds(int $keyId): array
	{
		return array_map('intval', DatabaseService::GetInstance()->ExecuteCredentialStatement(
			'SELECT permission_id FROM api_key_permissions WHERE api_key_id = ? ORDER BY permission_id',
			[$keyId]
		)->fetchAll(\PDO::FETCH_COLUMN));
	}

	/**
	 * Returns the row id of the given API key.
	 *
	 * @param string $apiKey
	 * @return int
	 */
	public function GetApiKeyId($apiKey, string $keyType = self::API_KEY_TYPE_DEFAULT)
	{
		$apiKey = DatabaseService::GetInstance()->FetchCredentialRow('api_keys', 'SELECT * FROM api_keys WHERE api_key = ?', [self::StoredValueOf($apiKey, $keyType)]);
		return $apiKey->id;
	}

	/**
	 * Returns the current user's valid (unexpired) key of the given type, creating one
	 * when they have none; only available for the recoverable calendar key (returns null for other types).
	 *
	 * Scoped to the current user, which it was not: the lookup matched on key_type alone,
	 * so the first person to open the calendar sharing dialog created the key and every
	 * other household member was then handed *that* key - a URL that authenticates as its
	 * creator, and that a subscribed calendar application keeps using indefinitely
	 * (sweep finding S17). Nobody noticed because the branch that consumes these keys was
	 * itself unreachable; both halves are fixed together.
	 *
	 * @param string $keyType One of the API_KEY_TYPE_* constants
	 * @return string|null
	 */
	public function GetOrCreateApiKey($keyType)
	{
		if ($keyType !== self::API_KEY_TYPE_SPECIAL_PURPOSE_CALENDAR_ICAL)
		{
			return null;
		}

		$active = DatabaseService::GetInstance()->ExecuteCredentialStatement(
			"SELECT k.api_key FROM api_keys k " . self::ACTIVE_SERVICE_PIN . "
			 WHERE k.key_type = ? AND k.user_id = ? AND k.expires > ? AND 'CALENDAR_VIEW' = ANY(p.leaves)
			 ORDER BY k.id LIMIT 1",
			[$keyType, VICTUAL_USER_ID, Instant::Now()]
		)->fetchColumn();
		if ($active !== false)
		{
			return $active;
		}

		// Never replace a revoked or narrowed subscription with a full version 1 key.
		if ($this->DB->api_keys()->where('key_type = :1 AND user_id = :2', $keyType, VICTUAL_USER_ID)->fetch() !== null)
		{
			throw new EInvalidApiQuery('The calendar sharing credential is no longer available');
		}

		return $this->CreateApiKey($keyType);
	}

	/**
	 * Checks that the given key exists with the given type and is not expired, and stamps
	 * last_used on the first success of each day (without advancing the db changed time,
	 * since that would make API clients refetch unchanged data).
	 *
	 * @param string|null $apiKey
	 * @param string $keyType One of the API_KEY_TYPE_* constants
	 * @return bool
	 */
	public function IsValidApiKey($apiKey, $keyType = self::API_KEY_TYPE_DEFAULT)
	{
		return $this->FindValidApiKey($apiKey, [$keyType]) !== null;
	}

	/**
	 * The unexpired key row matching the given key and one of the given types, or null;
	 * stamps last_used as IsValidApiKey() describes.
	 *
	 * One lookup for several types is sound because every type in one call must be stored
	 * the same way: StoredValueOf() is taken from the first, and a calendar key (stored as
	 * issued) mixed with a hashed type would compare one of them wrongly. The callers pass
	 * either a single type or USER_ISSUED_KEY_TYPES, which are all hashed.
	 *
	 * @param string[] $keyTypes
	 * @return \LessQL\Row|null
	 */
	public function FindValidApiKey(?string $apiKey, array $keyTypes)
	{
		if ($apiKey === null || $apiKey === '' || $keyTypes === [])
		{
			return null;
		}

		$calendar = $keyTypes === [self::API_KEY_TYPE_SPECIAL_PURPOSE_CALENDAR_ICAL];
		// Only LabelWorkerCredentialService can validate a worker session.
		if (!$calendar && array_diff($keyTypes, self::USER_ISSUED_KEY_TYPES) !== [])
		{
			return null;
		}

		// The calendar's six frozen operations predate the individual event reads.
		// Translate the original names to those exact reads at the credential boundary.
		// A new permission under the same catalog parent cannot widen a live feed.
		$sql = $calendar
			? "SELECT k.*, sc.id AS service_credential_id, array_to_json(ARRAY(
					SELECT event_read FROM " . self::CALENDAR_EVENT_READS . " AS calendar(operation, event_read)
					WHERE operation = ANY(p.leaves)
				)) AS calendar_reads
				FROM api_keys k " . self::ACTIVE_SERVICE_PIN . "
				JOIN users u ON u.id = k.user_id AND u.disabled_at IS NULL
				WHERE k.api_key = ? AND k.expires > ? AND k.key_type = ? AND 'CALENDAR_VIEW' = ANY(p.leaves)"
			: 'SELECT * FROM api_keys WHERE api_key = ? AND expires > ? AND key_type IN (' . implode(', ', array_fill(0, count($keyTypes), '?')) . ')';
		$apiKeyRow = DatabaseService::GetInstance()->FetchCredentialRow(
			'api_keys', $sql, [self::StoredValueOf($apiKey, $keyTypes[0]), Instant::Now(), ...array_values($keyTypes)]
		);

		if ($apiKeyRow === null)
		{
			return null;
		}

		// Only once a day, not once a request. A read-only GET used to issue a write on
		// every call, which is a write on the hot path of the endpoint clients poll most
		// and an invalidation of the row's cache line for a value nobody reads to the
		// second. The manage-keys screen shows a date; a date is what is kept accurate.
		// The configured zone's day, as the screen shows it: last_used is an instant now.
		$today = date('Y-m-d');

		if (Instant::ServerDateOf($apiKeyRow->last_used) !== $today)
		{
			// This should not change the database file modification time as this is used
			// to determine if REALLY something has changed
			$dbModTime = DatabaseService::GetInstance()->GetDbChangedTime();
			DatabaseService::GetInstance()->RunAsAuthenticationUpkeep(fn () => $apiKeyRow->update([
				'last_used' => Instant::Now()
			]));
			DatabaseService::GetInstance()->SetDbChangedTime($dbModTime);
		}

		return $apiKeyRow;
	}

	/**
	 * Records the key row that authenticated the current request.
	 */
	public function SetActingApiKey($apiKeyRow): void
	{
		$this->ActingApiKey = $apiKeyRow;
	}

	/**
	 * The key row that authenticated the current request, or null when it was not a key.
	 *
	 * @return \LessQL\Row|null
	 */
	public function GetActingApiKey()
	{
		return $this->ActingApiKey;
	}

	/**
	 * Whether the current request was authenticated by a read-only key.
	 */
	public function ActingKeyIsReadOnly(): bool
	{
		return $this->ActingApiKey !== null && (int)$this->ActingApiKey->read_only === 1;
	}

	public function ActingKeyIsScoped(): bool
	{
		return $this->ActingApiKey !== null && (int)$this->ActingApiKey->scoped === 1;
	}

	/** @return string[] The expanded ceiling. An empty scoped set authorizes no permission. */
	public function ActingKeyPermissions(): array
	{
		if (!$this->ActingKeyIsScoped())
		{
			return [];
		}

		return DatabaseService::GetInstance()->ExecuteCredentialStatement(
			'SELECT permission_name FROM api_key_permissions_resolved WHERE api_key_id = ? ORDER BY permission_name',
			[(int)$this->ActingApiKey->id]
		)->fetchAll(\PDO::FETCH_COLUMN);
	}

	/**
	 * Deletes the given API key.
	 *
	 * @param string $apiKey
	 */
	public function RemoveApiKey($apiKey, string $keyType = self::API_KEY_TYPE_DEFAULT)
	{
		DatabaseService::GetInstance()->ExecuteCredentialStatement('DELETE FROM api_keys WHERE api_key = ?', [self::StoredValueOf($apiKey, $keyType)]);
	}

	/**
	 * Generates a random 50 character key.
	 *
	 * @return string
	 */
	private function GenerateKey()
	{
		return RandomString(50);
	}
}
