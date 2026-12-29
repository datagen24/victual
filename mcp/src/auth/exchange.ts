import { createHash } from "node:crypto";
import { readFile } from "node:fs/promises";
import type { OAuthConfig } from "../config.js";
import type { Logger } from "../log.js";
import { AuthRefusal, invalidToken } from "./errors.js";
import { askProvider, type Issuer, type ProviderAnswer } from "./issuer.js";
import { verifyAccessToken, type AccessToken } from "./token.js";

/** This server's client in the realm. /api accepts a token from no other (plan 47 question 6). */
export const SIDECAR_CLIENT = "victual-mcp";

/** Every scope of Victual's starts with this: the bundles, and the one that names a grant slot. */
const VICTUAL_SCOPE_PREFIX = "victual";
/** The scope that carries the grant into the exchanged token (deploy/keycloak/adapter-recipe.json). */
const GRANT_SCOPE_PREFIX = "victual-grant:";

const ACCESS_TOKEN_TYPE = "urn:ietf:params:oauth:token-type:access_token";

/** What Keycloak answers when the user's token is no longer good, such as after its client was deleted. */
const SUBJECT_TOKEN_ERRORS = ["invalid_request", "invalid_grant", "invalid_token"];

interface Exchanged {
  token: string;
  expiresAtMs: number;
}

/**
 * Obtains the /api token for a user's MCP token (RFC 8693, ADR-0055 decision 7). The user's token
 * goes to the authorization server and nowhere else, and is never logged.
 *
 * Results are kept in memory until they expire, under a hash of the user's token and the
 * requested scopes. Losing them costs one more exchange.
 */
export class TokenExchange {
  private readonly cache = new Map<string, { result: Promise<Exchanged>; expiresAtMs: number }>();

  constructor(
    private readonly config: OAuthConfig,
    private readonly issuer: Issuer,
    private readonly log: Logger,
  ) {}

  /** @param scopes The scopes the call needs, all of them held by the user's token. */
  async exchange(jwt: string, accepted: AccessToken, scopes: readonly string[]): Promise<string> {
    const requested = [...scopes, ...accepted.scopes.filter((name) => name.startsWith(GRANT_SCOPE_PREFIX))];
    const id = createHash("sha256").update(JSON.stringify([jwt, requested])).digest("hex");
    const now = Date.now();

    let entry = this.cache.get(id);
    if (!entry || entry.expiresAtMs <= now) {
      for (const [key, { expiresAtMs }] of this.cache) if (expiresAtMs <= now) this.cache.delete(key);

      // The promise is stored, so requests that arrive together share one exchange.
      const created = { result: this.request(jwt, accepted, requested), expiresAtMs: Infinity };
      this.cache.set(id, created);
      created.result.then(
        ({ expiresAtMs }) => (created.expiresAtMs = expiresAtMs),
        () => this.cache.delete(id),
      );
      entry = created;
    }
    return (await entry.result).token;
  }

  private async request(jwt: string, accepted: AccessToken, requested: readonly string[]): Promise<Exchanged> {
    const answer = await this.ask({
      grant_type: "urn:ietf:params:oauth:grant-type:token-exchange",
      client_id: SIDECAR_CLIENT,
      client_assertion_type: "urn:ietf:params:oauth:client-assertion-type:jwt-bearer",
      client_assertion: await this.assertion(),
      subject_token: jwt,
      subject_token_type: ACCESS_TOKEN_TYPE,
      requested_token_type: ACCESS_TOKEN_TYPE,
      audience: this.config.apiAudience,
      scope: requested.join(" "),
    });

    const token = answer.body.access_token;
    if (answer.status !== 200 || typeof token !== "string") throw this.refused(answer);

    const expiresAtMs = await this.check(token, accepted, requested);
    return { token, expiresAtMs };
  }

  /** The pod's service-account token, read every time because the kubelet replaces it. */
  private async assertion(): Promise<string> {
    try {
      return (await readFile(this.config.assertionFile, "utf8")).trim();
    } catch (error) {
      throw this.failure(`the service-account token could not be read: ${messageOf(error)}`);
    }
  }

  private async ask(form: Record<string, string>): Promise<ProviderAnswer> {
    try {
      return await askProvider(this.issuer.tokenEndpoint(), form);
    } catch (error) {
      if (error instanceof AuthRefusal) throw error;
      this.log.error(`the token endpoint could not be asked: ${messageOf(error)}`);
      throw new AuthRefusal(503, "the authorization server could not be reached");
    }
  }

  private refused({ status, body }: ProviderAnswer): AuthRefusal {
    const code = typeof body.error === "string" ? body.error : "no error code";
    const description = typeof body.error_description === "string" ? body.error_description : "";
    const detail = JSON.stringify(`${code} ${description}`.trim().slice(0, 300));
    if (status === 400 && SUBJECT_TOKEN_ERRORS.includes(code)) {
      // Logged too: a wrong audience setting is answered with the same code.
      this.log.warn(`the authorization server refused to exchange a token: ${detail}`);
      return invalidToken("the authorization server no longer accepts the access token");
    }
    return this.failure(`the token exchange was answered HTTP ${status}: ${detail}`);
  }

  /**
   * The second enforcement of the ceiling (ADR-0055 question 7): the same user and grant, for
   * /api alone, issued to this server, and with no scope that was not asked for. Scope names are
   * compared, which is stricter than comparing the permissions they expand to.
   */
  private async check(token: string, accepted: AccessToken, requested: readonly string[]): Promise<number> {
    let returned: AccessToken;
    try {
      returned = await verifyAccessToken(token, this.config.apiAudience, this.config, this.issuer);
    } catch (error) {
      if (error instanceof AuthRefusal && error.status === 503) throw error;
      throw this.failure(`the exchanged token was not accepted: ${messageOf(error)}`);
    }

    const wider = returned.scopes.filter((name) => name.startsWith(VICTUAL_SCOPE_PREFIX) && !requested.includes(name));
    const problem =
      returned.audiences.length !== 1
        ? "is for more audiences than /api"
        : returned.client !== SIDECAR_CLIENT
          ? "was issued to another client"
          : returned.subject !== accepted.subject
            ? "is for another user"
            : returned.grant !== accepted.grant
              ? "is for another grant"
              : wider.length > 0
                ? `has scopes that were not requested: ${wider.join(" ")}`
                : null;
    if (problem) throw this.failure(`the exchanged token ${problem}`);
    return returned.expiresAtMs;
  }

  /** A fault of the deployment. The log says what it is and the client only that it happened. */
  private failure(detail: string): AuthRefusal {
    this.log.error(detail);
    return new AuthRefusal(502, "the access token could not be exchanged for one Victual accepts");
  }
}

function messageOf(error: unknown): string {
  return error instanceof Error ? error.message : String(error);
}
