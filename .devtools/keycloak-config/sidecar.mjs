// The MCP sidecar end to end: a real Keycloak with deploy/keycloak applied, a real Victual and a
// real sidecar (plan 47 gates A, C and D). Prints one line per case and exits 1 when one fails.
// README.md, "The sidecar end to end", says how to run it.
//
// It starts the sidecar itself, on port 3000, with a proxy between it and Victual that records
// what the sidecar sends. The people and their links are seeded with psql, and the clients register
// at Victual. Everything it touches must be a throwaway.
import { createHash, createHmac, generateKeyPairSync, randomBytes, sign } from "node:crypto";
import { execFileSync, spawn } from "node:child_process";
import { once } from "node:events";
import { createServer } from "node:http";
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from "node:fs";
import { createRequire } from "node:module";
import { tmpdir } from "node:os";
import { join } from "node:path";
import * as L from "./lib.mjs";
import * as A from "../../deploy/keycloak/adapter.mjs";
import { startClaude } from "./claude.mjs";

const VICTUAL = L.ENV.VICTUAL_API_AUDIENCE.replace(/\/api$/, "");
const SIDECAR = L.ENV.VICTUAL_MCP_AUDIENCE;
const COMMAND = (process.env.SIDECAR_COMMAND ?? `${process.execPath} ${new URL("../../mcp/dist/main.js", import.meta.url).pathname}`).split(" ");
const PROXY_PORT = 8198;
const RUN = randomBytes(4).toString("hex");

let failed = 0;
/** Records a case: `run` returns [passed, what was seen]. */
async function kase(name, run) {
  let ok, seen;
  try { [ok, seen] = await run(); } catch (e) { [ok, seen] = [false, e.stack]; }
  if (!ok) failed++;
  console.log(`${ok ? "pass" : "FAIL"}  ${name}: ${seen}`);
}

const kc = L.kc;
const psql = (sql) => execFileSync("psql", ["-qtAX", "-v", "ON_ERROR_STOP=1", "-c", sql], { encoding: "utf8" }).trim();
const serviceAccount = (name) => `system:serviceaccount:${L.ENV.VICTUAL_NAMESPACE}:${name}`;

const recorded = [];
const proxy = createServer(async (req, res) => {
  const chunks = [];
  for await (const chunk of req) chunks.push(chunk);
  const body = Buffer.concat(chunks);
  recorded.push(JSON.stringify([req.method, req.url, req.headers, body.toString()]));
  const { host, connection, "content-length": length, "transfer-encoding": coding, ...headers } = req.headers;
  const answer = await fetch(VICTUAL + req.url, { method: req.method, headers, body: body.length ? body : undefined })
    .catch((error) => new Response(String(error.cause ?? error), { status: 502 }));
  res.writeHead(answer.status, { "content-type": answer.headers.get("content-type") ?? "application/json" });
  res.end(Buffer.from(await answer.arrayBuffer()));
}).listen(PROXY_PORT, "127.0.0.1");

const sa = L.startSaIssuer();
const work = mkdtempSync(join(tmpdir(), "victual-sidecar-"));
const assertionFile = join(work, "token");
writeFileSync(assertionFile, sa.mint(serviceAccount("victual-mcp")));
// Where the Victual under test reads its own, as the kubelet would put it there
if (!process.env.VICTUAL_OAUTH_ASSERTION_FILE) throw new Error("VICTUAL_OAUTH_ASSERTION_FILE has to name the file Victual reads");
writeFileSync(process.env.VICTUAL_OAUTH_ASSERTION_FILE, sa.mint(serviceAccount("victual")));

const sidecar = spawn(COMMAND[0], COMMAND.slice(1), {
  stdio: ["ignore", "pipe", "pipe"],
  env: {
    PATH: process.env.PATH, VICTUAL_BASE_URL: `http://127.0.0.1:${PROXY_PORT}`, MCP_PORT: new URL(SIDECAR).port, LOG_LEVEL: "debug",
    MCP_ENABLED_TOOLS: "all-read,stock-write,catalog-write", OAUTH_ISSUER: L.ISSUER, OAUTH_MCP_AUDIENCE: SIDECAR,
    OAUTH_API_AUDIENCE: L.ENV.VICTUAL_API_AUDIENCE, OAUTH_ASSERTION_FILE: assertionFile,
  },
});
let log = "";
for (const stream of [sidecar.stdout, sidecar.stderr]) stream.on("data", (chunk) => (log += chunk));

/** One JSON-RPC request; returns { status, challenge, result }. */
async function rpc(method, params, headers) {
  const response = await fetch(SIDECAR, {
    method: "POST",
    headers: { "content-type": "application/json", accept: "application/json, text/event-stream", "mcp-protocol-version": "2025-11-25", ...headers },
    body: JSON.stringify({ jsonrpc: "2.0", id: 1, method, params }),
  });
  const text = await response.text();
  const data = text.split("\n").find((line) => line.startsWith("data: "))?.slice(6) ?? text;
  let body; try { body = JSON.parse(data); } catch { body = {}; }
  return { status: response.status, challenge: response.headers.get("www-authenticate"), result: body.result, message: body.message };
}
const bearer = (token) => ({ authorization: `Bearer ${token}` });
const call = (token, name, args = {}) => rpc("tools/call", { name, arguments: args }, bearer(token));
const api = (path, token) => fetch(L.ENV.VICTUAL_API_AUDIENCE + path, { headers: bearer(token) });
/** Repeats `ready` until it returns something, for 20 seconds. */
const wait = async (what, ready) => {
  for (let i = 0; i < 100; i++) {
    const value = await ready().catch(() => null);
    if (value) return value;
    await L.sleep(200);
  }
  throw new Error(`${what} did not become ready`);
};
process.on("exit", () => sidecar.kill());

/** Adds a signing key to the realm and returns a function that signs any claims with it, for tokens Keycloak would not issue. */
let realmKey;
async function realmSigner() {
  const { privateKey } = generateKeyPairSync("rsa", { modulusLength: 2048 });
  const { id: parentId } = await kc.call("GET", "");
  const certs = async () => (await (await fetch(`${L.ISSUER}/protocol/openid-connect/certs`)).json()).keys.map((k) => k.kid);
  const before = await certs(), name = `harness-${RUN}`;
  // The lowest priority: Keycloak publishes the key and goes on signing with its own
  await kc.call("POST", "/components", { name, parentId, providerId: "rsa", providerType: "org.keycloak.keys.KeyProvider",
    config: { priority: ["0"], enabled: ["true"], active: ["true"], algorithm: ["RS256"], privateKey: [privateKey.export({ type: "pkcs8", format: "pem" })] } });
  [realmKey] = await kc.call("GET", `/components?name=${name}`);
  const kid = (await certs()).find((k) => !before.includes(k));
  const encode = (o) => Buffer.from(JSON.stringify(o)).toString("base64url");
  return (payload, header = {}) => {
    const input = `${encode({ alg: "RS256", typ: "JWT", kid, ...header })}.${encode(payload)}`;
    return `${input}.${sign("RSA-SHA256", Buffer.from(input), privateKey).toString("base64url")}`;
  };
}
/** The user agents that have read the realm's signing keys, from the access log run.sh turns on. */
const keyReads = () => [...readFileSync(join(L.HERE, ".work/kc.log"), "utf8").matchAll(/access GET \S*\/realms\/victual\/protocol\/openid-connect\/certs "([^"]*)"/g)].map((m) => m[1]);

try {
  await wait("the sidecar", async () => sidecar.exitCode === null && /listening/.test(log) && (await fetch(new URL("/healthz", SIDECAR))).ok);

  const signed = await realmSigner();
  psql("DELETE FROM oauth_signing_keys");

  // A person with a Keycloak account, linked to Victual's first administrator
  const username = `sidecar-${RUN}`, password = randomBytes(12).toString("hex");
  await kc.call("POST", "/users", { username, enabled: true, email: `${username}@example.invalid`, emailVerified: true, firstName: "A", lastName: "B", credentials: [{ type: "password", value: password, temporary: false }] });
  const [person] = await kc.call("GET", `/users?username=${username}&exact=true`);
  const userId = psql("SELECT min(id) FROM users");
  const link = () => psql(`INSERT INTO user_identities (issuer, subject, user_id) VALUES ('${L.ISSUER}', '${person.id}', ${userId})`);
  link();

  /** Registers a client as an assistant does, at the address Keycloak names. */
  const { registration_endpoint: REGISTER, issuer } = await (await fetch(`${L.ISSUER}/.well-known/oauth-authorization-server`)).json();
  const register = async (changes = {}) => {
    const response = await fetch(REGISTER, {
      method: "POST", headers: { "content-type": "application/json" },
      body: JSON.stringify({ client_name: `Assistant ${RUN}`, redirect_uris: [L.REDIRECT], token_endpoint_auth_method: "none", scope: "victual:read.base", ...changes }),
    });
    return { status: response.status, ...(await response.json()) };
  };
  /** Makes every registration so far an hour old, which clears the hourly limit and expires the unused ones. */
  const anHourLater = () => psql("UPDATE oauth_clients SET created_at = created_at - interval '61 minutes'");
  const atKeycloak = async (id) => (await kc.call("GET", `/clients?clientId=${id}`))[0];
  // What earlier runs left: the next registrations remove those clients, and their slots are free
  psql("UPDATE oauth_grants SET revoked_at = now() WHERE revoked_at IS NULL; UPDATE oauth_clients SET freed_at = freed_at - interval '1 hour'");
  anHourLater();

  // Keycloak may still hold the key of an earlier run's service-account issuer
  await wait("the service-account issuer", async () =>
    (await L.tokenCall({ grant_type: "client_credentials", client_id: A.OWNER, ...L.assertion(sa.mint(serviceAccount("victual"))) })).body.access_token);
  const client = await register();

  await kase("Keycloak names Victual's endpoint, and a client registers there", async () => {
    const made = await atKeycloak(client.client_id);
    return [REGISTER === `${VICTUAL}/oauth/register` && issuer === L.ISSUER && client.status === 201 && made.consentRequired && made.publicClient && !made.fullScopeAllowed,
      `${REGISTER}; ${client.client_id} in ${made?.attributes[A.SLOT_ATTR]}`];
  });

  const apiKey = randomBytes(25).toString("hex");
  psql(`INSERT INTO api_keys (api_key, user_id, expires, key_type) VALUES ('${createHash("sha256").update(apiKey).digest("hex")}', ${userId}, now() + interval '1 hour', 'default')`);
  const connected = async () => (await fetch(`${L.ENV.VICTUAL_API_AUDIENCE}/user/connected-apps`, { headers: { "victual-api-key": apiKey } })).json();
  const disconnect = async (id) => {
    const { id: grant } = (await connected()).find((app) => app.client_id === id);
    return (await fetch(`${L.ENV.VICTUAL_API_AUDIENCE}/user/connected-apps/${grant}/revoke`, { method: "POST", headers: { "victual-api-key": apiKey } })).status;
  };

  /** Signs the person in and approves `scope`, as a client does that was told to ask for it. */
  const login = async (scope) => {
    const page = await L.browserLogin({ clientId: client.client_id, params: { scope: `openid ${scope}`, resource: SIDECAR }, steps: [{ username, password }] });
    if (!page.code) throw new Error(`login: ${page.error} ${page.text}`);
    const { body } = await L.redeem(page, client.client_id);
    if (!body.access_token) throw new Error(`redeem: ${JSON.stringify(body)}`);
    return body;
  };

  await kase("a request without a token leads to the authorization server", async () => {
    const { status, challenge } = await rpc("tools/list", {}, {});
    const metadata = await (await fetch(/resource_metadata="([^"]+)"/.exec(challenge)[1])).json();
    return [status === 401 && metadata.resource === SIDECAR && metadata.authorization_servers[0] === L.ISSUER && /scope="victual:read\.base"$/.test(challenge), `${status}; ${JSON.stringify(metadata)}`];
  });

  const first = await login("victual:read.base"), read = first.access_token;
  await kase("a read token reads, and the list shows the write tools", async () => {
    const list = await rpc("tools/list", {}, bearer(read)), overview = await call(read, "stock_overview");
    const names = list.result?.tools.map((t) => t.name) ?? [];
    return [names.includes("create_location") && names.includes("consume_product") && overview.status === 200 && !overview.result.isError, `${names.length} tools; ${overview.result?.content[0].text}`];
  });

  let write;
  await kase("a write is refused with the scopes to ask for, and works once they are granted", async () => {
    const args = { name: `Shelf ${RUN}` };
    const refused = await call(read, "create_location", args);
    const scope = /error="insufficient_scope".*scope="([^"]+)"/.exec(refused.challenge)?.[1];
    write = (await login(scope)).access_token;
    const done = await call(write, "create_location", args);
    const rows = psql(`SELECT count(*) FROM locations WHERE name = '${args.name}'`);
    return [refused.status === 403 && done.status === 200 && !done.result.isError && rows === "1", `${refused.status} "${scope}"; ${done.result?.content[0].text}`];
  });

  await kase("a tool of each scope works with that scope alone", async () => {
    const text = [];
    for (const [scope, name, args] of [
      ["victual:shopping", "add_to_shopping_list", null], ["victual:stock", "inventory_product", null], ["victual:catalog", "create_product_group", { name: `Group ${RUN}` }],
    ]) {
      const [unit, location] = psql("SELECT (SELECT min(id) FROM quantity_units) || ',' || (SELECT min(id) FROM locations)").split(",");
      if (args === null) psql(`INSERT INTO products (name, location_id, qu_id_purchase, qu_id_stock) VALUES ('Rice ${RUN} ${scope}', ${location}, ${unit}, ${unit})`);
      const product = Number(psql(`SELECT coalesce(max(id), 0) FROM products`));
      const token = (await login(`victual:read.base ${scope}`)).access_token;
      const answer = await call(token, name, args ?? { product_id: product, ...(name === "inventory_product" ? { new_amount: 3 } : { amount: 1 }) });
      if (answer.status !== 200 || answer.result.isError) return [false, `${name}: ${answer.status} ${answer.challenge} ${JSON.stringify(answer.result)}`];
      text.push(answer.result.content[0].text);
    }
    return [true, text.join(" | ")];
  });

  await kase("a stock token changes a due date without changing the count", async () => {
    const product = Number(psql(`SELECT id FROM products WHERE name = 'Rice ${RUN} victual:stock'`));
    const token = (await login("victual:read.base victual:stock")).access_token;
    const answer = await call(token, "set_due_date", { product_id: product, due_date: "2035-10-08" });
    const saved = psql(`SELECT count(*) FROM stock WHERE product_id = ${product} AND amount = 3 AND best_before_date = '2035-10-08'`);
    return [answer.status === 200 && !answer.result?.isError && saved === "1", `HTTP ${answer.status}, matching entries ${saved}`];
  });

  await kase("Victual's audit names the person, the sidecar and the client", async () => {
    const rows = psql(`SELECT count(*) FROM victual_auth.auth_audit WHERE event = 'token_exchange_used' AND client_id = '${client.client_id}' AND exchanger = 'victual-mcp' AND subject = '${person.id}' AND user_id = ${userId}`);
    return [Number(rows) > 0, `${rows} exchanged tokens recorded`];
  });

  await kase("each side refuses the other's token", async () => {
    const exchanged = recorded.map((entry) => JSON.parse(entry)[2].authorization).find(Boolean).slice("Bearer ".length);
    const atVictual = await api("/user", read), own = await api("/user", exchanged), atSidecar = await call(exchanged, "stock_overview");
    return [atVictual.status === 401 && own.status === 200 && atSidecar.status === 401, `user's at /api ${atVictual.status}; exchanged at /api ${own.status}; exchanged at the sidecar ${atSidecar.status} ${atSidecar.message}`];
  });

  await kase("both sides refuse an ID token, no signature and an HMAC with the public key", async () => {
    const [head, body] = read.split("."), { kid } = JSON.parse(Buffer.from(head, "base64url"));
    const encode = (o) => Buffer.from(JSON.stringify(o)).toString("base64url");
    const { keys } = await (await fetch(`${L.ISSUER}/protocol/openid-connect/certs`)).json();
    const forged = `${encode({ alg: "HS256", kid })}.${body}`;
    const tokens = [first.id_token, `${encode({ alg: "none", kid })}.${body}.`, `${forged}.${createHmac("sha256", keys.find((k) => k.kid === kid).n).update(forged).digest("base64url")}`];
    const statuses = [];
    for (const token of tokens) statuses.push((await call(token, "stock_overview")).status, (await api("/user", token)).status);
    return [statuses.every((s) => s === 401), statuses.join(" ")];
  });

  const exchangedRead = recorded.map((entry) => JSON.parse(entry)[2].authorization).find(Boolean).slice("Bearer ".length);
  /**
   * What /api and the sidecar answer to a token each. The sidecar cannot know what only Victual
   * knows, so Victual's refusal of a tool's request arrives as a failed tool: "tool failed" here.
   */
  const both = async (forApi, forSidecar) => {
    const [a, b] = [await api("/user", forApi), await call(forSidecar, "stock_overview")];
    const failure = b.result?.isError && b.result.content[0].text;
    return { statuses: `${a.status} ${failure ? "tool failed" : b.status}`, text: `/api ${a.status} ${(await a.json()).error_message ?? ""}; sidecar ${b.status} ${failure || (b.message ?? "")}` };
  };
  /** Both sides' answers while a change to the database holds, for a token exchanged before and one that was not, and after it. */
  const whileChanged = async (change, undo) => {
    const unexchanged = (await login("victual:read.base")).access_token;
    change();
    const held = await both(exchangedRead, read), fresh = await both(exchangedRead, unexchanged), list = await rpc("tools/list", {}, bearer(read));
    undo();
    const after = await both(exchangedRead, read);
    return [[held, fresh].every((seen) => seen.statuses === "401 tool failed" && /sidecar 200 unauthorized: Victual answered 401/.test(seen.text)) && list.status === 401 && after.statuses === "200 200",
      `${held.text}; the sidecar with a token it had not exchanged: ${fresh.text.split("; ")[1]}; its tool list ${list.status}; afterwards ${after.statuses}`];
  };
  const now = Math.floor(Date.now() / 1000);
  // Each differs from the accepted token in one claim, and is signed with a key of the realm
  for (const [name, change, accepted] of [
    ["a token signed with the realm's key is accepted", (c) => c, true],
    ["an audience list with others beside its own is accepted", (c) => ({ ...c, aud: [].concat(c.aud, "http://localhost:9999/other") }), true],
    ["a token without an audience", ({ aud, ...c }) => c],
    ["an empty audience", (c) => ({ ...c, aud: "" })],
    ["an empty list of audiences", (c) => ({ ...c, aud: [] })],
    ["another service's audience", (c) => ({ ...c, aud: "http://localhost:9999/other" })],
    ["an audience that only starts like its own", (c) => ({ ...c, aud: `${[].concat(c.aud)[0]}/` })],
    ["the other side's audience", (c) => ({ ...c, aud: [].concat(c.aud).includes(SIDECAR) ? L.ENV.VICTUAL_API_AUDIENCE : SIDECAR })],
    ["an expired token", (c) => ({ ...c, iat: now - 600, exp: now - 120 })],
    ["a token without an expiry", ({ exp, ...c }) => c],
    ["another issuer", (c) => ({ ...c, iss: `${L.KC}/realms/master` })],
  ]) {
    await kase(accepted ? name : `both sides refuse: ${name}`, async () => {
      const seen = await both(...[exchangedRead, read].map((t) => signed(change(L.claims(t)))));
      return [seen.statuses === (accepted ? "200 200" : "401 401"), seen.text];
    });
  }

  await kase("medication records need their own scope, and one scope has both", async () => {
    const seen = {};
    for (const name of ["base", "medications", "all"]) {
      const token = (await login(`victual:read.${name}`)).access_token;
      const forApi = signed({ ...L.claims(exchangedRead), scope: L.claims(token).scope });
      const [records, refills, stock] = [await api("/consumption/recipes", forApi), await api("/refills", forApi), await api("/stock", forApi)];
      seen[name] = [records.status, refills.status, stock.status, (await call(token, "stock_overview")).status].join(" ");
    }
    return [seen.base === "403 403 200 200" && seen.medications === "200 200 403 403" && seen.all === "200 200 200 200", JSON.stringify(seen)];
  });

  await kase("both sides refuse a disabled user, and accept the user again afterwards", () => whileChanged(
    () => psql(`UPDATE users SET disabled_at = now() WHERE id = ${userId}`), () => psql(`UPDATE users SET disabled_at = NULL WHERE id = ${userId}`)));

  await kase("both sides refuse a person without a link, and accept a linked one", () => whileChanged(
    () => psql(`DELETE FROM user_identities WHERE subject = '${person.id}'`), link));

  await kase("a static MCP key still works, and a key and a token together are refused", async () => {
    const key = randomBytes(25).toString("hex");
    psql(`INSERT INTO api_keys (api_key, user_id, expires, key_type) VALUES ('${createHash("sha256").update(key).digest("hex")}', ${userId}, now() + interval '1 hour', 'mcp')`);
    const alone = await call(key, "stock_overview"), both = await rpc("tools/list", {}, { ...bearer(read), "victual-api-key": key });
    return [alone.status === 200 && !alone.result.isError && both.status === 400, `${alone.status} ${alone.result?.content[0].text}; both ${both.status}`];
  });

  await kase("unlinking the person stops a token that is still good", async () => {
    psql(`DELETE FROM user_identities WHERE subject = '${person.id}'`);
    const { status, message } = await rpc("tools/list", {}, bearer(read));
    link();
    const again = await rpc("tools/list", {}, bearer(read));
    return [status === 401 && again.status === 200, `${status} ${message}; linked again ${again.status}`];
  });

  await kase("another workload's service account cannot exchange", async () => {
    writeFileSync(assertionFile, sa.mint(serviceAccount("victual-label-worker")));
    const token = (await login("victual:read.base")).access_token;
    const { status, challenge } = await call(token, "stock_overview");
    writeFileSync(assertionFile, sa.mint(serviceAccount("victual-mcp")));
    const again = await call(token, "stock_overview");
    return [status === 502 && challenge === null && again.status === 200, `${status}; with its own ${again.status}`];
  });

  await kase("the user consents in Keycloak and disconnects just that app in Victual", async () => {
    const { chromium } = createRequire(import.meta.url)("playwright");
    const browser = await chromium.launch();
    const callback = createServer((req, res) => {
      res.writeHead(200, { "Content-Type": "text/plain", "Cache-Control": "no-store" });
      res.end("Return to Victual");
    });
    try {
      callback.listen(0, "127.0.0.1");
      await once(callback, "listening");
      const redirect = `http://127.0.0.1:${callback.address().port}/callback`;
      const name = `Browser ${RUN}`, { client_id } = await register({ client_name: name, redirect_uris: [redirect] });
      const page = await browser.newPage();
      page.setDefaultTimeout(10000);
      await page.goto(`${VICTUAL}/login`);
      await page.click("#provider-login-button");
      await page.fill("#username", username);
      await page.fill("#password", password);
      await page.click("#kc-login");
      await page.locator(".logout-button").first().waitFor({ state: "attached" });

      const verifier = randomBytes(32).toString("base64url"), state = randomBytes(16).toString("hex");
      const query = new URLSearchParams({
        client_id, redirect_uri: redirect, response_type: "code", scope: "openid victual:read.base", resource: SIDECAR,
        state, code_challenge_method: "S256", code_challenge: createHash("sha256").update(verifier).digest("base64url"),
      });
      await page.goto(`${L.ISSUER}/protocol/openid-connect/auth?${query}`);
      await page.getByText(/View the household data .*but not your medication records/).first().waitFor();
      await page.click('[name="accept"]');
      await page.waitForURL(url => url.href.startsWith(redirect + "?"));
      const answer = new URL(page.url()).searchParams;
      if (answer.get("state") !== state || !answer.get("code")) throw new Error("Missing or unrelated authorization");
      const { body: { access_token } } = await L.redeem({ verifier, code: answer.get("code") }, client_id, null, L.REALM, redirect);
      const list = token => rpc("tools/list", {}, bearer(token));
      const before = await list(access_token);
      const grant = (await connected()).find(app => app.client_id === client_id);
      await page.goto(`${VICTUAL}/connectedapps`);
      const row = page.locator("#connected-apps-table tr").filter({ hasText: name });
      const button = row.locator(`.revoke-app-button[data-grant-id="${grant.id}"]`);
      await button.click();
      const [response] = await Promise.all([
        page.waitForResponse(r => r.request().method() === "POST" && r.url() === `${L.ENV.VICTUAL_API_AUDIENCE}/user/connected-apps/${grant.id}/revoke`),
        page.waitForNavigation(),
        page.locator(".bootbox .btn-success").click(),
      ]);
      const after = await list(access_token), other = await list(read);
      return [before.status === 200 && response.status() === 204 && await row.count() === 0 &&
        after.status === 401 && other.status === 200 && !(await atKeycloak(client_id)),
        `before ${before.status}, revoke ${response.status()}, after ${after.status}, other app ${other.status}`];
    } finally {
      callback.close();
      await browser.close();
    }
  });

  await kase("disconnecting an app ends it at Keycloak too, and no other app of the same sign-in", async () => {
    const jar = new L.Jar(), grants = [];
    for (const [i, id] of [client.client_id, (await register()).client_id].entries()) {
      const page = await L.browserLogin({ clientId: id, params: { scope: "openid victual:read.base", resource: SIDECAR }, steps: i ? [] : [{ username, password }], jar });
      const { body } = await L.redeem(page, id);
      grants.push({ id, ...body, sid: L.claims(body.access_token).sid, first: (await call(body.access_token, "stock_overview")).status });
    }
    const [gone, kept] = grants;
    const refresh = ({ id, refresh_token }) => L.tokenCall({ grant_type: "refresh_token", client_id: id, refresh_token });
    const { body: newer } = await refresh(gone), revoked = await disconnect(gone.id);
    // The sidecar still holds what it exchanged the first token for, and has to exchange the newer one
    const after = await call(gone.access_token, "stock_overview"), unexchanged = await call(newer.access_token, "stock_overview");
    const other = await call(kept.access_token, "stock_overview");
    const refreshed = [(await refresh({ id: gone.id, ...newer })).status, (await refresh(kept)).status];
    return [gone.first === 200 && kept.first === 200 && gone.sid === kept.sid && revoked === 204 && (after.status === 401 || after.result.isError) && unexchanged.status === 401 && /invalid_token/.test(unexchanged.challenge) && other.status === 200 && refreshed.join() === "401,200" && !(await atKeycloak(gone.id)),
      `one session: ${gone.sid === kept.sid}; disconnected: ${after.message ?? after.result.content[0].text}, and ${unexchanged.status} ${unexchanged.message}; other ${other.status}; refresh ${refreshed}`];
  });

  await kase("registrations at the same time get slots of their own", async () => {
    anHourLater();
    const made = await Promise.all(Array.from({ length: 6 }, () => register()));
    const slots = await Promise.all(made.map(async (m) => (await atKeycloak(m.client_id))?.attributes[A.SLOT_ATTR]));
    return [made.every((m) => m.status === 201) && new Set(slots).size === 6, `${made.map((m) => m.status)}; ${slots}`];
  });

  await kase("unused clients expire, also one that is gone from Keycloak already", async () => {
    const unused = psql("SELECT client_id FROM oauth_clients WHERE freed_at IS NULL AND first_used_at IS NULL").split("\n");
    await kc.call("DELETE", `/clients/${(await atKeycloak(unused[0])).id}`);
    anHourLater();
    await register();
    const left = (await Promise.all(unused.map(atKeycloak))).filter(Boolean).length;
    const live = psql(`SELECT count(*) FROM oauth_clients WHERE freed_at IS NULL AND client_id IN ('${unused.join("','")}')`);
    return [unused.length >= 6 && left === 0 && live === "0", `${unused.length} were unused; ${left} left at Keycloak, ${live} in Victual`];
  });

  if (process.env.INSPECTOR_CLI) {
    await kase("MCP Inspector reads, key restrictions and immediate permission removal", async () => {
      const { inspect } = await import("./mcp-inspector.mjs");
      await inspect({ url: SIDECAR, psql, userId, apiKey, rpc, call });
      return [true, "six reads and key checks"];
    });
  }

  const claude = await startClaude({ url: SIDECAR, directory: work, steps: [{ username, password }] });
  let claudeId;
  await kase("Claude Code registers through Victual, asks to read, and reads", async () => {
    const { ok, request, consent, problem } = await claude.login();
    claudeId = request?.client_id;
    const [app] = psql(`SELECT name FROM oauth_clients WHERE client_id = '${claudeId}'`).split("\n");
    const result = ok ? await claude.call("stock_overview") : problem;
    return [ok && app !== "" && !/victual:(stock|shopping|catalog)/.test(request.scope) && consent.length > 0 && /product/i.test(result),
      `${claude.version}; "${app}"; scope "${request?.scope}"; consent ${JSON.stringify(consent)}; ${result.slice(0, 120)}`];
  });

  await kase("Claude Code receives the expiring product and cookable recipe by name", async () => {
    // Use the rice bought in the stock case. The original date check has already run.
    const rice = `Rice ${RUN} victual:stock`, dish = `Risotto ${RUN}`;
    const product = psql(`SELECT id FROM products WHERE name = '${rice}'`);
    psql(`UPDATE stock SET best_before_date = current_date + 2 WHERE product_id = ${product};
      INSERT INTO recipes (name, base_servings, desired_servings, type) VALUES ('${dish}', 1, 1, 'normal');
      INSERT INTO recipes_pos (recipe_id, product_id, amount, qu_id)
        SELECT r.id, p.id, 1, p.qu_id_stock FROM recipes r CROSS JOIN products p
        WHERE r.name = '${dish}' AND p.id = ${product}`);
    const due = await claude.call("expiring_soon", { days: 7 });
    const dinner = await claude.call("recipes_i_can_cook");
    return [due.includes(rice) && dinner.includes(dish), "check the tool results sent to the model"];
  });

  await kase("Claude Code is refused a write, steps up, and writes", async () => {
    const name = `Claude ${RUN}`, count = () => psql(`SELECT count(*) FROM locations WHERE name = '${name}'`);
    const refused = await claude.call("create_location", { name }), before = count();
    const { ok, request, consent, problem } = await claude.login();
    const result = ok ? await claude.call("create_location", { name }) : problem;
    const app = (await connected()).find((a) => a.client_id === claudeId);
    return [before === "0" && ok && /victual:catalog/.test(request.scope) && request.client_id === claudeId && consent?.length > 0 && count() === "1" && app.used_scopes.includes("victual:catalog"),
      `refused: ${refused.slice(0, 120)}; scope "${request?.scope}"; consent ${JSON.stringify(consent)}; ${result.slice(0, 120)}; the page shows ${app?.used_scopes}`];
  });

  await kase("Claude Code loses access when it is disconnected, and registers again after a logout", async () => {
    await disconnect(claudeId);
    const refused = await claude.call("stock_overview");
    // Without the logout it asks for its last token's scopes, the slot of the removed client included
    await claude.logout();
    const { ok, request, problem } = await claude.login();
    const result = ok ? await claude.call("stock_overview") : problem;
    return [!/product/i.test(refused) && ok && request.client_id !== claudeId && /product/i.test(result), `while disconnected: ${refused.slice(0, 120) || "no tool"}; ${request?.client_id}; ${result.slice(0, 300)}`];
  });
  claude.close();

  await kase("tokens that name unknown keys make each side read the keys once a minute at most", async () => {
    // Nothing has read them for a minute now, so each side may, once
    let last = keyReads().length;
    for (let quiet = 0; quiet < 62; quiet++) {
      await L.sleep(1000);
      const count = keyReads().length;
      if (count !== last) [last, quiet] = [count, 0];
    }
    const forged = (t) => signed(L.claims(t), { kid: randomBytes(8).toString("hex") });
    const statuses = new Set();
    for (let i = 0; i < 5; i++) for (const { statuses: s } of await Promise.all(Array.from({ length: 6 }, () => both(forged(exchangedRead), forged(read))))) statuses.add(s);
    await L.sleep(1000);
    const reads = keyReads().slice(last);
    return [[...statuses].join() === "401 401" && reads.length === 2 && new Set(reads).size === 2, `30 tokens each: ${[...statuses]}; keys read by ${reads.map((r) => `"${r}"`).join(" and ")}`];
  });

  await kase("no user's token reached Victual, and no token is in the sidecar's log", async () => {
    const signatures = [read, write].map((t) => t.split(".")[2]);
    const sent = recorded.join("\n");
    return [recorded.length > 0 && !signatures.some((s) => sent.includes(s)) && !/eyJ/.test(log), `${recorded.length} requests, ${log.length} bytes of log`];
  });

} catch (error) {
  failed++;
  console.error(error);
} finally {
  if (failed) console.error(log);
  if (realmKey) await kc.call("DELETE", `/components/${realmKey.id}`).catch(console.error);
  sidecar.kill();
  sa.close();
  proxy.close();
  rmSync(work, { recursive: true });
}
process.exit(failed ? 1 : 0);
