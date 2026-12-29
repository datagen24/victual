// The MCP sidecar end to end: a real Keycloak with deploy/keycloak applied, a real Victual and a
// real sidecar (plan 47 gates A and C). Prints one line per case and exits 1 when one fails.
// README.md, "The sidecar end to end", says how to run it.
//
// It starts the sidecar itself, on port 3000, with a proxy between it and Victual that records
// what the sidecar sends. The database is seeded with psql, because Victual has no client
// registration yet. Everything it touches must be a throwaway.
import { createHash, createHmac, randomBytes } from "node:crypto";
import { execFileSync, spawn } from "node:child_process";
import { createServer } from "node:http";
import { mkdtempSync, rmSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { join } from "node:path";
import * as L from "./lib.mjs";
import * as A from "../../deploy/keycloak/adapter.mjs";

const VICTUAL = L.ENV.VICTUAL_API_AUDIENCE.replace(/\/api$/, "");
const SIDECAR = L.ENV.VICTUAL_MCP_AUDIENCE;
const COMMAND = (process.env.SIDECAR_COMMAND ?? `${process.execPath} ${new URL("../../mcp/dist/main.js", import.meta.url).pathname}`).split(" ");
const RECIPE = A.loadRecipe(new URL("../../deploy/keycloak/adapter-recipe.json", import.meta.url).pathname);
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

try {
  await wait("the sidecar", async () => sidecar.exitCode === null && /listening/.test(log) && (await fetch(new URL("/healthz", SIDECAR))).ok);

  // A person with a Keycloak account, linked to Victual's first administrator
  const username = `sidecar-${RUN}`, password = randomBytes(12).toString("hex");
  await kc.call("POST", "/users", { username, enabled: true, email: `${username}@example.invalid`, emailVerified: true, firstName: "A", lastName: "B", credentials: [{ type: "password", value: password, temporary: false }] });
  const [person] = await kc.call("GET", `/users?username=${username}&exact=true`);
  const userId = psql("SELECT min(id) FROM users");
  const link = () => psql(`INSERT INTO user_identities (issuer, subject, user_id) VALUES ('${L.ISSUER}', '${person.id}', ${userId})`);
  link();

  // An assistant, registered as Victual will do it
  const used = (await kc.call("GET", "/clients?max=500")).map((c) => c.attributes?.[A.SLOT_ATTR]).filter(Boolean);
  const slot = A.slotNames(RECIPE).find((name) => !used.includes(name));
  // Keycloak may still hold the key of an earlier run's service-account issuer
  const adapter = await wait("the service-account issuer", async () =>
    (await L.tokenCall({ grant_type: "client_credentials", client_id: A.OWNER, ...L.assertion(sa.mint(serviceAccount("victual"))) })).body.access_token);
  const client = await A.registerMcpClient(L.ISSUER, adapter, RECIPE, { clientId: `assistant-${RUN}`, redirectUris: [L.REDIRECT], slot });
  psql(`UPDATE oauth_clients SET freed_at = now(), registration_token = NULL WHERE slot = '${slot}' AND freed_at IS NULL;
    INSERT INTO oauth_clients (client_id, slot, redirect_uris, scopes) VALUES ('${client.clientId}', '${slot}', ARRAY['${L.REDIRECT}'], ARRAY['victual:read', 'victual:shopping', 'victual:stock', 'victual:catalog'])`);

  /** Signs the person in and approves `scope`, as a client does that was told to ask for it. */
  const login = async (scope) => {
    const page = await L.browserLogin({ clientId: client.clientId, params: { scope: `openid ${scope}`, resource: SIDECAR }, steps: [{ username, password }] });
    if (!page.code) throw new Error(`login: ${page.error} ${page.text}`);
    const { body } = await L.redeem(page, client.clientId);
    if (!body.access_token) throw new Error(`redeem: ${JSON.stringify(body)}`);
    return body;
  };

  await kase("a request without a token leads to the authorization server", async () => {
    const { status, challenge } = await rpc("tools/list", {}, {});
    const metadata = await (await fetch(/resource_metadata="([^"]+)"/.exec(challenge)[1])).json();
    return [status === 401 && metadata.resource === SIDECAR && metadata.authorization_servers[0] === L.ISSUER && /scope="victual:read"$/.test(challenge), `${status}; ${JSON.stringify(metadata)}`];
  });

  const first = await login("victual:read"), read = first.access_token;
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
      const token = (await login(`victual:read ${scope}`)).access_token;
      const answer = await call(token, name, args ?? { product_id: product, ...(name === "inventory_product" ? { new_amount: 3 } : { amount: 1 }) });
      if (answer.status !== 200 || answer.result.isError) return [false, `${name}: ${answer.status} ${answer.challenge} ${JSON.stringify(answer.result)}`];
      text.push(answer.result.content[0].text);
    }
    return [true, text.join(" | ")];
  });

  await kase("Victual's audit names the person, the sidecar and the client", async () => {
    const rows = psql(`SELECT count(*) FROM victual_auth.auth_audit WHERE event = 'token_exchange_used' AND client_id = '${client.clientId}' AND exchanger = 'victual-mcp' AND subject = '${person.id}' AND user_id = ${userId}`);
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
    const token = (await login("victual:read")).access_token;
    const { status, challenge } = await call(token, "stock_overview");
    writeFileSync(assertionFile, sa.mint(serviceAccount("victual-mcp")));
    const again = await call(token, "stock_overview");
    return [status === 502 && challenge === null && again.status === 200, `${status}; with its own ${again.status}`];
  });

  await kase("a deleted client's token is no longer exchanged", async () => {
    const token = (await login("victual:read")).access_token;
    await A.deregisterMcpClient(L.ISSUER, client);
    const { status, challenge, message } = await call(token, "stock_overview");
    return [status === 401 && /invalid_token/.test(challenge), `${status} ${message}`];
  });

  await kase("no user's token reached Victual, and no token is in the sidecar's log", async () => {
    const signatures = [read, write].map((t) => t.split(".")[2]);
    const sent = recorded.join("\n");
    return [recorded.length > 0 && !signatures.some((s) => sent.includes(s)) && !/eyJ/.test(log), `${recorded.length} requests, ${log.length} bytes of log`];
  });

  psql(`UPDATE oauth_clients SET freed_at = now() WHERE client_id = '${client.clientId}'`);
} catch (error) {
  failed++;
  console.error(error);
} finally {
  if (failed) console.error(log);
  sidecar.kill();
  sa.close();
  proxy.close();
  rmSync(work, { recursive: true });
}
process.exit(failed ? 1 : 0);
