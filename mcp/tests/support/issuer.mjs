// A stand-in authorization server: discovery, a key set and RFC 8693 token exchange on a local
// port. `state` changes what it answers and records what it was asked.
import { createServer } from "node:http";
import { createHmac, generateKeyPairSync } from "node:crypto";
import { exportJWK, SignJWT } from "jose";

export const MCP_AUDIENCE = "http://localhost:3000/mcp";
export const API_AUDIENCE = "http://localhost:8080/api";
export const GRANT = "slot-07";

const listen = (server) => new Promise((resolve) => server.listen(0, "127.0.0.1", resolve));
const body = async (req) => {
  let text = "";
  for await (const chunk of req) text += chunk;
  return text;
};

export async function startIssuer() {
  const rsa = generateKeyPairSync("rsa", { modulusLength: 2048 });
  const ec = generateKeyPairSync("ec", { namedCurve: "P-256" });
  const keys = [
    { ...(await exportJWK(rsa.publicKey)), kid: "rsa-1", use: "sig", alg: "RS256" },
    { ...(await exportJWK(ec.publicKey)), kid: "ec-1", use: "sig", alg: "ES256" },
    { ...(await exportJWK(rsa.publicKey)), kid: "enc-1", use: "enc", alg: "RSA-OAEP" },
  ];
  const state = { keyFetches: 0, exchanges: [], down: false, claims: {}, answer: null, discovery: {} };

  const server = createServer(async (req, res) => {
    const answer = (status, value) => {
      res.writeHead(status, { "content-type": "application/json" });
      res.end(JSON.stringify(value));
    };
    if (state.down) return answer(500, {});
    if (req.url === "/.well-known/openid-configuration") {
      return answer(200, { issuer, jwks_uri: `${issuer}/certs`, token_endpoint: `${issuer}/token`, ...state.discovery });
    }
    if (req.url === "/certs") {
      state.keyFetches++;
      return answer(200, { keys });
    }
    const form = Object.fromEntries(new URLSearchParams(await body(req)));
    state.exchanges.push(form);
    if (state.answer) return answer(...state.answer);
    const token = await mint({
      aud: form.audience,
      azp: form.client_id,
      scope: `profile ${form.scope}`,
      ...state.claims,
    });
    return answer(200, { access_token: token, token_type: "Bearer" });
  });
  await listen(server);
  const issuer = `http://127.0.0.1:${server.address().port}`;

  /** Signs a user's MCP token, with `claims` over the usual ones; undefined removes a claim. */
  function mint(claims = {}, { header = {}, key = rsa.privateKey } = {}) {
    const now = Math.floor(Date.now() / 1000);
    const payload = {
      iss: issuer, sub: "alice", aud: [MCP_AUDIENCE, "victual-mcp"], azp: "assistant", typ: "Bearer",
      victual_client: GRANT, scope: `openid victual:read.base victual-grant:${GRANT}`, iat: now, exp: now + 300, ...claims,
    };
    return new SignJWT(JSON.parse(JSON.stringify(payload))).setProtectedHeader({ alg: "RS256", kid: "rsa-1", ...header }).sign(key);
  }

  /** A token whose signature part is made by hand, for algorithms the issuer never uses. */
  function forge(alg) {
    const encode = (value) => Buffer.from(JSON.stringify(value)).toString("base64url");
    const now = Math.floor(Date.now() / 1000);
    const input = `${encode({ alg, kid: "rsa-1" })}.${encode({ iss: issuer, sub: "alice", aud: MCP_AUDIENCE, azp: "a", typ: "Bearer", victual_client: GRANT, exp: now + 300 })}`;
    // The public key as the HMAC secret is the known confusion attack.
    const secret = rsa.publicKey.export({ type: "spki", format: "pem" });
    return `${input}.${alg === "none" ? "" : createHmac("sha256", secret).update(input).digest("base64url")}`;
  }

  return { issuer, state, mint, forge, ecKey: ec.privateKey, close: () => new Promise((resolve) => server.close(resolve)) };
}

/** A Victual that records each request and accepts per-route answers for tool tests. */
export async function startVictual() {
  const state = { requests: [], capabilities: {}, capabilitiesStatus: 200, routes: new Map() };
  const server = createServer(async (req, res) => {
    const path = new URL(req.url, "http://x").pathname;
    state.requests.push({ path, method: req.method, headers: req.headers, body: await body(req) });
    const [status, value] =
      state.routes.get(req.url)?.(req) ??
      (path === "/api/user/capabilities" ? [state.capabilitiesStatus, state.capabilities] : req.method === "GET" ? [200, []] : [403, {}]);
    res.writeHead(status, { "content-type": "application/json" });
    res.end(JSON.stringify(value));
  });
  await listen(server);
  return { state, url: `http://127.0.0.1:${server.address().port}`, close: () => new Promise((resolve) => server.close(resolve)) };
}
