<?php

namespace Victual\Services\OAuth;

use GuzzleHttp\Client;
use GuzzleHttp\RequestOptions;

/**
 * The HTTP requests Victual makes to the authorization server, all of them for a JSON object.
 *
 * Every address comes from the operator's settings or from the discovery document found there,
 * never from a request or a token. An answer is accepted only from the address that was asked, with
 * the expected status and within a size limit.
 */
class ProviderHttp
{
	private const CONNECT_TIMEOUT_SECONDS = 2;
	private const TIMEOUT_SECONDS = 4;
	private const MAX_BYTES = 262144;

	/**
	 * The discovery document, once it is known to be the configured issuer's.
	 *
	 * @return array<mixed>
	 * @throws \Exception When it cannot be read or names another issuer
	 */
	public function Discover(): array
	{
		$discovery = $this->Request('GET', OAuthSettings::DiscoveryUrl());

		if (($discovery['issuer'] ?? null) !== VICTUAL_OAUTH_ISSUER)
		{
			throw new \RuntimeException('the discovery document names another issuer than OAUTH_ISSUER');
		}

		return $discovery;
	}

	/**
	 * An address from the discovery document that Victual itself may ask. It is https, or http
	 * when the document was read over http too.
	 *
	 * @throws \RuntimeException When the document has no such address
	 */
	public static function Endpoint(array $discovery, string $name): string
	{
		$url = $discovery[$name] ?? null;
		$scheme = is_string($url) ? self::Scheme($url) : '';

		if ($scheme !== 'https' && !($scheme === 'http' && self::Scheme(OAuthSettings::DiscoveryUrl()) === 'http'))
		{
			throw new \RuntimeException('the discovery document has no ' . $name . ' that may be used');
		}

		return $url;
	}

	/** @return array<mixed> */
	public function Get(string $url): array
	{
		return $this->Request('GET', $url);
	}

	/**
	 * @param array<string, string> $fields Sent as an HTML form is
	 * @return array<mixed>
	 */
	public function Post(string $url, #[\SensitiveParameter] array $fields): array
	{
		return $this->Request('POST', $url, [RequestOptions::FORM_PARAMS => $fields]);
	}

	/**
	 * Sends a request with a bearer token, and JSON when there is a body.
	 *
	 * @return array<mixed> Empty when the expected status is 204
	 * @throws \RuntimeException With the status as its code when it is not the expected one
	 */
	public function Send(string $method, string $url, #[\SensitiveParameter] string $token, int $expectedStatus, ?array $body = null): array
	{
		return $this->Request($method, $url, [
			RequestOptions::HEADERS => ['Accept' => 'application/json', 'Authorization' => 'Bearer ' . $token]
		] + ($body === null ? [] : [RequestOptions::JSON => $body]), $expectedStatus);
	}

	/** @return array<mixed> */
	private function Request(string $method, string $url, #[\SensitiveParameter] array $options = [], int $expectedStatus = 200): array
	{
		$client = new Client([
			RequestOptions::CONNECT_TIMEOUT => self::CONNECT_TIMEOUT_SECONDS,
			RequestOptions::TIMEOUT => self::TIMEOUT_SECONDS,
			// A redirect could lead anywhere, and the answer has to come from the address asked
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

		$response = $client->request($method, $url, $options + [RequestOptions::HEADERS => ['Accept' => 'application/json']]);

		if ($response->getStatusCode() !== $expectedStatus)
		{
			throw new \RuntimeException($url . ' answered HTTP ' . $response->getStatusCode(), $response->getStatusCode());
		}

		if ($expectedStatus === 204)
		{
			return [];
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

	private static function Scheme(string $url): string
	{
		return strtolower((string)parse_url($url, PHP_URL_SCHEME));
	}
}
