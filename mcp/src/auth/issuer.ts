import { importJWK, type CryptoKey, type JWK } from "jose";
import type { OAuthConfig } from "../config.js";
import type { Logger } from "../log.js";
import { AuthRefusal } from "./errors.js";

/** The accepted algorithms. The key decides which one applies, never the token. */
const ALGORITHM_OF_KEY_TYPE: Readonly<Record<string, string>> = { RSA: "RS256", EC: "ES256" };

const TIMEOUT_MS = 4_000;
const MAX_ANSWER_BYTES = 262_144;
const MAX_KEYS = 32;
const MIN_MS_BETWEEN_FETCHES = 60_000;
const MAX_AGE_MS = 3_600_000;

export interface SigningKey {
  key: CryptoKey | Uint8Array;
  algorithm: string;
}

interface IssuerData {
  keys: ReadonlyMap<string, SigningKey>;
  tokenEndpoint: string;
}

/** An answer of the authorization server: its status and its JSON object. */
export interface ProviderAnswer {
  status: number;
  body: Record<string, unknown>;
}

/**
 * One request to the authorization server. Every address comes from the operator's settings or
 * from the discovery document found there, never from a request or a token. A redirect is
 * refused, because it could lead anywhere.
 */
export async function askProvider(url: string, form?: Record<string, string>): Promise<ProviderAnswer> {
  const response = await fetch(url, {
    method: form ? "POST" : "GET",
    headers: { accept: "application/json" },
    ...(form ? { body: new URLSearchParams(form) } : {}),
    redirect: "error",
    signal: AbortSignal.timeout(TIMEOUT_MS),
  });

  const chunks: Uint8Array[] = [];
  let size = 0;
  for await (const chunk of response.body ?? []) {
    size += chunk.length;
    if (size > MAX_ANSWER_BYTES) throw new Error(`${url} answered more than ${MAX_ANSWER_BYTES} bytes`);
    chunks.push(chunk);
  }

  let body: unknown;
  try {
    body = JSON.parse(Buffer.concat(chunks).toString("utf8"));
  } catch {
    body = null;
  }
  if (typeof body !== "object" || body === null || Array.isArray(body)) {
    throw new Error(`${url} answered HTTP ${response.status} without a JSON object`);
  }
  return { status: response.status, body: body as Record<string, unknown> };
}

/**
 * The pinned issuer: its signing keys and its token endpoint, both from one discovery document.
 *
 * They are kept in this process's memory, a pure cache (ADR-0055 decision 3, plan 47
 * question 3). A token that names an unknown key causes a fetch, because keys rotate, but at
 * most one a minute, whether it succeeds or not. Data older than an hour is fetched again, so
 * that a withdrawn key stops working. If that fails the old data stays in use, but a key it does
 * not have cannot be judged until a fetch succeeds.
 */
export class Issuer {
  private data: IssuerData | null = null;
  private fetchedAt = -Infinity;
  private attemptedAt = -Infinity;
  private lastFetchFailed = false;
  private pending: Promise<void> | null = null;

  constructor(
    private readonly config: OAuthConfig,
    private readonly log: Logger,
    /** Replaced by a test. */
    private readonly now: () => number = Date.now,
  ) {}

  /** The key with this id, or null when the issuer does not have it. */
  async findKey(id: string): Promise<SigningKey | null> {
    const known = this.data?.keys.get(id);
    if (!known || this.now() - this.fetchedAt > MAX_AGE_MS) await this.refresh();

    const key = this.data?.keys.get(id) ?? null;
    if (!key && this.lastFetchFailed) {
      // Not a 401: the client would discard a token that may be good.
      throw new AuthRefusal(503, "the signing keys of the authorization server could not be read");
    }
    return key;
  }

  /** Where tokens are exchanged. Known once a key was found, which every exchange follows. */
  tokenEndpoint(): string {
    if (!this.data) throw new AuthRefusal(503, "the authorization server could not be read");
    return this.data.tokenEndpoint;
  }

  /** Fetches unless an attempt was made in the last minute. Requests that arrive together share it. */
  private async refresh(): Promise<void> {
    if (!this.pending) {
      if (this.now() - this.attemptedAt <= MIN_MS_BETWEEN_FETCHES) return;
      this.attemptedAt = this.now();
      this.pending = this.fetch().finally(() => {
        this.pending = null;
      });
    }
    await this.pending;
  }

  private async fetch(): Promise<void> {
    try {
      this.data = await this.read();
      this.fetchedAt = this.now();
      this.lastFetchFailed = false;
    } catch (error) {
      this.lastFetchFailed = true;
      this.log.error(
        `the signing keys of ${this.config.issuer} could not be read: ${error instanceof Error ? error.message : String(error)}`,
      );
    }
  }

  private async read(): Promise<IssuerData> {
    const discovery = await this.get(this.config.discoveryUrl);
    if (discovery.issuer !== this.config.issuer) {
      throw new Error("the discovery document names another issuer than OAUTH_ISSUER");
    }
    const tokenEndpoint = this.endpoint(discovery, "token_endpoint");
    const keys = await usableKeys((await this.get(this.endpoint(discovery, "jwks_uri"))).keys);
    if (keys.size === 0) throw new Error("the key set has no RS256 or ES256 signing key");
    return { keys, tokenEndpoint };
  }

  private async get(url: string): Promise<Record<string, unknown>> {
    const { status, body } = await askProvider(url);
    if (status !== 200) throw new Error(`${url} answered HTTP ${status}`);
    return body;
  }

  /** An address from the discovery document: https, or http when the document was read over http too. */
  private endpoint(discovery: Record<string, unknown>, name: string): string {
    const value = discovery[name];
    const protocol = typeof value === "string" && URL.canParse(value) ? new URL(value).protocol : "";
    if (protocol !== "https:" && !(protocol === "http:" && new URL(this.config.discoveryUrl).protocol === "http:")) {
      throw new Error(`the discovery document has no ${name} that may be used`);
    }
    return value as string;
  }
}

/** The signing keys a token may name, by their id. */
async function usableKeys(keys: unknown): Promise<Map<string, SigningKey>> {
  const usable = new Map<string, SigningKey>();
  for (const candidate of Array.isArray(keys) ? keys.slice(0, MAX_KEYS) : []) {
    const jwk = (candidate ?? {}) as JWK;
    const algorithm = ALGORITHM_OF_KEY_TYPE[String(jwk.kty)];
    if (!algorithm || !jwk.kid || (jwk.use ?? "sig") !== "sig" || (jwk.alg ?? algorithm) !== algorithm) continue;
    try {
      // The public members only, whatever else the document holds.
      const { kty, n, e, crv, x, y } = jwk;
      const members = kty === "RSA" ? { kty, n, e } : { kty, crv, x, y };
      usable.set(jwk.kid, { key: await importJWK(members as JWK, algorithm), algorithm });
    } catch {
      // A key of another curve or a malformed one: tokens that name it are refused.
    }
  }
  return usable;
}
