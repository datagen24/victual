/**
 * A request refused before any JSON-RPC processing, as the HTTP answer it becomes.
 *
 * `error` is an OAuth error code (RFC 6750 section 3.1) and is what puts a challenge on the
 * answer. A failure of the authorization server or of this deployment has none, because a new
 * login would not help the client.
 */
export class AuthRefusal extends Error {
  constructor(
    readonly status: 400 | 401 | 403 | 502 | 503,
    message: string,
    readonly error?: "invalid_request" | "invalid_token" | "insufficient_scope",
    /** The scopes the client should ask for; the read scope when absent. */
    readonly scopes?: readonly string[],
  ) {
    super(message);
  }
}

/** A token this server does not accept. The client may obtain another one. */
export function invalidToken(message: string): AuthRefusal {
  return new AuthRefusal(401, message, "invalid_token");
}
