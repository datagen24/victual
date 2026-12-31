// The credential -> outbound-headers seam, per §2 and §4 of the interface spec and ADR-0052
// decision 8. It is the one place that knows what a client presents and what Victual gets for
// it; no tool does.
//
// There are two branches. A static key *is* the Victual API key, forwarded unchanged. An OAuth
// access token is validated, exchanged for one Victual accepts, and goes no further (ADR-0055
// decision 7).
import type { OAuthConfig } from "../config.js";
import type { Logger } from "../log.js";
import { AuthRefusal, invalidToken } from "./errors.js";
import { TokenExchange } from "./exchange.js";
import { Issuer } from "./issuer.js";
import { heldFor, READ_SCOPE, SCOPES } from "./scopes.js";
import { verifyAccessToken } from "./token.js";

export interface ResolvedCredential {
  /** Headers to attach to every REST call made on behalf of this request. */
  headers: Record<string, string>;
  /** Absent for keys, whose read permissions Victual checks on the request. */
  allowsBaseRead?: boolean;
}

/** Who sent a request, before it is known what the request does. */
export interface Caller {
  /** The Victual scopes of its access token, or null for a static key, which has none. */
  scopes: readonly string[] | null;
  /**
   * What to attach to the REST calls. For a token, `scopes` are the ones the call needs, and
   * must all be among the token's.
   */
  credentialFor(scopes: readonly string[]): Promise<ResolvedCredential>;
}

export type Resolver = (headers: HeaderSource) => Promise<Caller>;

export class UnauthenticatedError extends Error {}

type HeaderSource = Headers | Record<string, string | string[] | undefined>;

function header(source: HeaderSource, name: string): string | undefined {
  if (source instanceof Headers) return source.get(name) ?? undefined;
  const value = source[name];
  return Array.isArray(value) ? value[0] : value;
}

function bearerOf(headers: HeaderSource): string | undefined {
  const authorization = header(headers, "authorization");
  return authorization?.toLowerCase().startsWith("bearer ") ? authorization.slice("bearer ".length).trim() : undefined;
}

/**
 * The static-key branch. `Authorization: Bearer <key>` is canonical; the raw
 * `VICTUAL-API-KEY: <key>` header is also accepted for parity with Victual itself (§4.1). A
 * request with neither throws — the caller answers 401 before any JSON-RPC processing. Never a
 * query-string key (issue #86, sweep finding S11).
 */
export function resolveCredential(headers: HeaderSource): ResolvedCredential {
  const key = bearerOf(headers) ?? header(headers, "victual-api-key")?.trim();

  if (!key) {
    throw new UnauthenticatedError("no bearer token or VICTUAL-API-KEY header");
  }

  // VICTUAL-API-KEY-TYPE asks Victual to accept this key only if it is an MCP-type key
  // (issue #208, spec §4.2): MCP access is then granted and revoked on its own, and a
  // regular key handed to an assistant does not work through here. A Victual without
  // #208 ignores the header, so this is safe to send to either.
  return { headers: { "VICTUAL-API-KEY": key, "VICTUAL-API-KEY-TYPE": "mcp" } };
}

/**
 * The resolver for this deployment. Without an issuer every credential is a static key.
 *
 * With one, a bearer value that contains a dot is an access token: Victual's keys are letters
 * and digits, and a JWT always has two dots. A token is accepted or refused here and is never
 * tried as a key, so that it cannot reach Victual.
 */
export function createResolver(config: OAuthConfig | null, log: Logger): Resolver {
  const staticKey = (headers: HeaderSource): Caller => {
    const credential = resolveCredential(headers);
    return { scopes: null, credentialFor: async () => credential };
  };
  if (!config) return async (headers) => staticKey(headers);

  const issuer = new Issuer(config, log);
  const exchange = new TokenExchange(config, issuer, log);

  return async (headers) => {
    const key = header(headers, "victual-api-key");
    if (key?.includes(".")) throw invalidToken("an access token belongs in the Authorization header");

    const bearer = bearerOf(headers);
    if (!bearer?.includes(".")) return staticKey(headers);
    if (key) {
      throw new AuthRefusal(400, "send either an access token or an API key, not both", "invalid_request");
    }

    const accepted = await verifyAccessToken(bearer, config.mcpAudience, config, issuer);
    return {
      scopes: SCOPES.filter((scope) => accepted.scopes.includes(scope)),
      credentialFor: async (scopes) => ({
        allowsBaseRead: heldFor(scopes, READ_SCOPE) !== undefined,
        headers: { Authorization: `Bearer ${await exchange.exchange(bearer, accepted, scopes)}` },
      }),
    };
  };
}
