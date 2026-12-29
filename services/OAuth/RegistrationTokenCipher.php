<?php

namespace Victual\Services\OAuth;

/**
 * Encrypts the registration tokens in oauth_clients (plan 47 question 7), so that a copy of the
 * database does not let its reader change or delete clients. AES-256-GCM, with a key derived from
 * OAUTH_REGISTRATION_KEY, and bound to the client id, so that one row's value is no use in another.
 */
class RegistrationTokenCipher
{
	private const CIPHER = 'aes-256-gcm';
	private const IV_BYTES = 12;
	private const TAG_BYTES = 16;
	/** Says how the rest was made, so that another way can be added later. */
	private const PREFIX = 'v1:';

	public static function Encrypt(#[\SensitiveParameter] string $token, string $clientId): string
	{
		$iv = random_bytes(self::IV_BYTES);
		$encrypted = openssl_encrypt($token, self::CIPHER, self::Key(), OPENSSL_RAW_DATA, $iv, $tag, $clientId, self::TAG_BYTES);

		return $encrypted === false ? throw new \RuntimeException('the registration token could not be encrypted') : self::PREFIX . base64_encode($iv . $tag . $encrypted);
	}

	/** @return string|null Null when it was encrypted with another key or for another client */
	public static function Decrypt(string $stored, string $clientId): ?string
	{
		$raw = str_starts_with($stored, self::PREFIX) ? (string)base64_decode(substr($stored, strlen(self::PREFIX)), true) : '';
		$token = strlen($raw) <= self::IV_BYTES + self::TAG_BYTES ? false : openssl_decrypt(substr($raw, self::IV_BYTES + self::TAG_BYTES), self::CIPHER, self::Key(),
			OPENSSL_RAW_DATA, substr($raw, 0, self::IV_BYTES), substr($raw, self::IV_BYTES, self::TAG_BYTES), $clientId);

		return $token === false ? null : $token;
	}

	private static function Key(): string
	{
		return hash_hkdf('sha256', VICTUAL_OAUTH_REGISTRATION_KEY, 32, 'victual oauth registration token');
	}
}
