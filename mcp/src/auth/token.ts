import { decodeJwt, decodeProtectedHeader, errors, jwtVerify, type JWTPayload } from "jose";
import type { OAuthConfig } from "../config.js";
import { invalidToken } from "./errors.js";
import type { Issuer } from "./issuer.js";

const CLOCK_SKEW_SECONDS = 60;
const ACCEPTED_ALGORITHMS = ["RS256", "ES256"];

/** The claims of an accepted access token that this server reads. */
export interface AccessToken {
  subject: string;
  /** The grant slot of the client the user approved (ADR-0055 question 32). */
  grant: string;
  /** Every scope name of the token, those of the authorization server included. */
  scopes: readonly string[];
  /** The client the token was issued to. */
  client: string;
  audiences: readonly string[];
  expiresAtMs: number;
}

/**
 * Accepts an access token that the pinned issuer signed for `audience`, or refuses it
 * (ADR-0055 decision 3). The same checks as services/OAuth/AccessTokenValidator.php.
 */
export async function verifyAccessToken(jwt: string, audience: string, config: OAuthConfig, issuer: Issuer): Promise<AccessToken> {
  let header, unverified: JWTPayload;
  try {
    if (jwt.split(".").length !== 3) throw new Error();
    header = decodeProtectedHeader(jwt);
    unverified = decodeJwt(jwt);
  } catch {
    throw invalidToken("the access token is malformed");
  }

  // Compared before the signature, so that a token of some other issuer cannot cause a fetch of
  // this one's keys. jwtVerify compares the verified claim again.
  if (unverified.iss !== config.issuer) throw invalidToken("the access token is from another issuer");
  if (!ACCEPTED_ALGORITHMS.includes(String(header.alg)) || typeof header.kid !== "string" || header.kid === "") {
    throw invalidToken("the access token is not signed with an accepted algorithm and a named key");
  }

  const signingKey = await issuer.findKey(header.kid);
  if (!signingKey) throw invalidToken("the access token is signed with an unknown key");

  let claims: JWTPayload;
  try {
    ({ payload: claims } = await jwtVerify(jwt, signingKey.key, {
      algorithms: [signingKey.algorithm],
      issuer: config.issuer,
      audience,
      clockTolerance: CLOCK_SKEW_SECONDS,
      requiredClaims: ["exp"],
    }));
  } catch (error) {
    throw invalidToken(`the access token ${reasonOf(error)}`);
  }

  // An ID token is signed with the same key. Keycloak marks an access token with the typ claim
  // "Bearer"; RFC 9068 marks one in the header.
  if (claims.typ !== "Bearer" && !["at+jwt", "application/at+jwt"].includes(String(header.typ).toLowerCase())) {
    throw invalidToken("the token is not an access token");
  }

  const { sub, victual_client: grant, azp, scope = "" } = claims;
  if (!isName(sub) || !isName(grant) || !isName(azp) || typeof scope !== "string") {
    throw invalidToken("the access token does not name its user and client");
  }

  return {
    subject: sub,
    grant,
    client: azp,
    scopes: scope.split(" ").filter((name) => name !== ""),
    audiences: [claims.aud ?? []].flat(),
    expiresAtMs: (claims.exp as number) * 1000,
  };
}

function isName(value: unknown): value is string {
  return typeof value === "string" && value !== "";
}

function reasonOf(error: unknown): string {
  if (error instanceof errors.JWTExpired) return "has expired";
  if (error instanceof errors.JWTClaimValidationFailed) {
    if (error.claim === "aud") return "is for another audience";
    if (error.claim === "nbf") return "is not valid yet";
    if (error.claim === "exp") return "has no expiry";
  }
  return "could not be verified";
}
