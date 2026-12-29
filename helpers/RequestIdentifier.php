<?php

namespace Victual\Helpers;

/**
 * The identifier of the HTTP request being served, or of the bin/ command being run (ADR-0062
 * decision 1). The response header, the host's log lines and every transaction in the PostgreSQL
 * log carry the same one.
 *
 * Diagnostic only: it is never stored in a domain table and never decides what a caller may do.
 */
class RequestIdentifier
{
	public const HEADER = 'X-Request-Id';

	private const ACCEPTED_UPSTREAM = '/^[A-Za-z0-9._:-]{1,64}$/D';

	private static ?string $Id = null;
	private static ?string $UpstreamId = null;

	/**
	 * Starts a request with a new identifier, so that nothing of the previous one is left in a
	 * process that serves several.
	 *
	 * @param string $upstreamId The X-Request-Id the caller sent. The caller chooses it, so it never
	 *        becomes the identifier: it is logged beside it, and dropped when it is malformed
	 */
	public static function StartRequest(string $upstreamId = ''): void
	{
		self::$Id = self::Generate();
		self::$UpstreamId = preg_match(self::ACCEPTED_UPSTREAM, $upstreamId) === 1 ? $upstreamId : null;
	}

	/** 32 hexadecimal characters. A command calls no StartRequest() and gets one for its whole run. */
	public static function Current(): string
	{
		return self::$Id ??= self::Generate();
	}

	/** @return array{request_id: string, upstream_request_id?: string} What a log record carries */
	public static function LogContext(): array
	{
		return ['request_id' => self::Current()]
			+ (self::$UpstreamId === null ? [] : ['upstream_request_id' => self::$UpstreamId]);
	}

	private static function Generate(): string
	{
		return bin2hex(random_bytes(16));
	}
}
