// The access-token branch (ADR-0055 decisions 3 and 7) over real sockets: a stand-in issuer, a
// Victual that records what it is sent, and the sidecar between them.
import { after, afterEach, before, beforeEach, test } from "node:test";
import assert from "node:assert/strict";
import { mkdtemp, readFile, rm, writeFile } from "node:fs/promises";
import { tmpdir } from "node:os";
import { join } from "node:path";
import { decodeJwt } from "jose";
import { buildServer } from "../../dist/server.js";
import { Issuer } from "../../dist/auth/issuer.js";
import { permissionsOf, scopesOf, READ_SCOPE, READ_ALL_SCOPE, READ_MEDICATIONS_SCOPE, SCOPES, SCOPE_OF_PERMISSION } from "../../dist/auth/scopes.js";
import { createLogger } from "../../dist/log.js";
import { ALL_TOOLS } from "../../dist/tools/index.js";
import { API_AUDIENCE, GRANT, MCP_AUDIENCE, startIssuer, startVictual } from "../support/issuer.mjs";

const EVERYTHING = ["STOCK_ENTRIES_READ", "PRODUCTS_READ", "QUANTITY_UNITS_READ", "SHOPPING_LIST_ITEMS_READ", "RECIPES_READ", "RECIPE_INGREDIENTS_READ", "RECIPE_NESTINGS_READ", "SHOPPING_LIST_ITEMS_CREATE", "STOCK_CONSUME"];
const ASSERTION = "projected.service-account.token";

let idp, victual, sidecar, base, directory, config, logged;
const original = { error: console.error, log: console.log };

before(async () => {
  directory = await mkdtemp(join(tmpdir(), "victual-mcp-"));
});
after(() => rm(directory, { recursive: true }));

beforeEach(async () => {
  logged = [];
  console.error = console.log = (line) => logged.push(String(line));
  [idp, victual] = await Promise.all([startIssuer(), startVictual()]);
  await writeFile(join(directory, "token"), `${ASSERTION}\n`);
  victual.state.capabilities = { key_type: null, read_only: true, permissions: ["STOCK_ENTRIES_READ", "PRODUCTS_READ", "QUANTITY_UNITS_READ"], user_permissions: EVERYTHING };
  config = {
    VICTUAL_BASE_URL: victual.url,
    MCP_PORT: 0,
    MCP_ENABLED_TOOLS: ["stock_overview", "add_to_shopping_list", "consume_product", "create_product", "lookup_barcode"],
    MCP_REQUEST_TIMEOUT_MS: 2000,
    LOG_LEVEL: "debug",
    oauth: {
      issuer: idp.issuer,
      mcpAudience: MCP_AUDIENCE,
      apiAudience: API_AUDIENCE,
      discoveryUrl: `${idp.issuer}/.well-known/openid-configuration`,
      assertionFile: join(directory, "token"),
    },
  };
  sidecar = buildServer(config);
  await sidecar.listen("127.0.0.1");
  base = `http://127.0.0.1:${sidecar.httpServer.address().port}`;
});

afterEach(async () => {
  Object.assign(console, original);
  await sidecar.close();
  await Promise.all([idp.close(), victual.close()]);
});

const rpc = (message, headers) =>
  fetch(`${base}/mcp`, {
    method: "POST",
    headers: {
      "content-type": "application/json",
      accept: "application/json, text/event-stream",
      "mcp-protocol-version": "2025-11-25",
      ...headers,
    },
    body: JSON.stringify(Array.isArray(message) ? message : { jsonrpc: "2.0", id: 1, ...message }),
  });
const bearer = (token) => ({ authorization: `Bearer ${token}` });
const list = (token) => rpc({ method: "tools/list" }, bearer(token));
const call = (name, args, token) => rpc({ method: "tools/call", params: { name, arguments: args } }, bearer(token));
const overview = (token) => call("stock_overview", {}, token);

async function result(response) {
  const text = await response.text();
  const data = text.split("\n").find((line) => line.startsWith("data: "));
  return JSON.parse(data ? data.slice(6) : text).result;
}

/** One case of a test, named in its failure. Not a subtest: the hooks would run again for it. */
async function check(name, run) {
  try {
    await run();
  } catch (error) {
    throw new Error(`${name}: ${error.message}`, { cause: error });
  }
}

async function refused(response, status, message) {
  assert.equal(response.status, status);
  assert.match((await response.json()).message, message);
  assert.deepEqual(victual.state.requests, []);
}

test("the protected-resource metadata is served at the RFC 9728 path and at the root", async () => {
  for (const path of ["/.well-known/oauth-protected-resource/mcp", "/.well-known/oauth-protected-resource"]) {
    const response = await fetch(base + path);
    assert.equal(response.status, 200);
    assert.deepEqual(await response.json(), {
      resource: MCP_AUDIENCE,
      authorization_servers: [idp.issuer],
      scopes_supported: ["victual:read.base"],
      bearer_methods_supported: ["header"],
      resource_name: "Victual MCP",
    });
    assert.equal((await fetch(base + path, { method: "POST" })).status, 405);
  }
  assert.equal((await fetch(`${base}/.well-known/oauth-protected-resource/api`)).status, 404);
});

test("without an issuer the metadata is a 404 and a token is forwarded as any key is", async () => {
  const classic = buildServer({ ...config, oauth: undefined });
  await classic.listen("127.0.0.1");
  try {
    const url = `http://127.0.0.1:${classic.httpServer.address().port}`;
    assert.equal((await fetch(`${url}/.well-known/oauth-protected-resource/mcp`)).status, 404);
    const response = await fetch(`${url}/mcp`, { method: "POST" });
    assert.equal(response.headers.get("www-authenticate"), 'Bearer realm="victual-mcp"');

    const headers = { "content-type": "application/json", accept: "application/json, text/event-stream", ...bearer("a.b.c") };
    await fetch(`${url}/mcp`, { method: "POST", headers, body: JSON.stringify({ jsonrpc: "2.0", id: 1, method: "tools/list" }) });
    assert.equal(victual.state.requests[0].headers["victual-api-key"], "a.b.c");
  } finally {
    await classic.close();
  }
});

test("a request without a credential is told where to log in and to ask only for the read scope", async () => {
  const response = await rpc({ method: "tools/list" }, {});
  assert.equal(response.status, 401);
  assert.equal(
    response.headers.get("www-authenticate"),
    'Bearer resource_metadata="http://localhost:3000/.well-known/oauth-protected-resource/mcp", scope="victual:read.base"',
  );
});

test("a token is exchanged for one Victual accepts, and never reaches Victual or the log", async () => {
  const token = await idp.mint();
  assert.equal((await result(await overview(token))).isError, undefined);

  const [exchange] = idp.state.exchanges;
  assert.deepEqual(exchange, {
    grant_type: "urn:ietf:params:oauth:grant-type:token-exchange",
    client_id: "victual-mcp",
    client_assertion_type: "urn:ietf:params:oauth:client-assertion-type:jwt-bearer",
    client_assertion: ASSERTION,
    subject_token: token,
    subject_token_type: "urn:ietf:params:oauth:token-type:access_token",
    requested_token_type: "urn:ietf:params:oauth:token-type:access_token",
    audience: API_AUDIENCE,
    scope: `victual:read.base victual-grant:${GRANT}`,
  });

  assert.ok(victual.state.requests.length > 0);
  const sent = JSON.stringify(victual.state.requests);
  const signature = token.split(".")[2];
  assert.ok(!sent.includes(signature));
  assert.ok(victual.state.requests.every(({ headers }) => headers.authorization?.startsWith("Bearer ey") && !headers["victual-api-key"]));
  const output = logged.join("\n");
  assert.ok(!output.includes(signature) && !output.includes(ASSERTION));
});

test("an exchanged token is reused until it expires, and parallel requests share one exchange", async () => {
  const token = await idp.mint();
  await Promise.all([overview(token), overview(token), overview(token)]);
  await overview(token);
  assert.equal(idp.state.exchanges.length, 1);

  await overview(await idp.mint({ sub: "bob" })).then((r) => assert.equal(r.status, 502)); // the stub answers for alice
  idp.state.claims = { sub: "bob" };
  await overview(await idp.mint({ sub: "bob" }));
  assert.equal(idp.state.exchanges.length, 3);

  // Within the clock skew of the check, and already past for the cache
  idp.state.claims = { exp: Math.floor(Date.now() / 1000) - 5 };
  const other = await idp.mint({ jti: "other" });
  await overview(other);
  await overview(other);
  assert.equal(idp.state.exchanges.length, 5);
});

test("a call is exchanged for the scopes it needs, not for all the token has", async () => {
  const token = await idp.mint({ scope: `victual:read.base victual:shopping victual:stock victual-grant:${GRANT}` });
  await overview(token);
  await call("consume_product", { product_id: 1, amount: 1 }, token);
  assert.deepEqual(
    idp.state.exchanges.map(({ scope }) => scope),
    [`victual:read.base victual-grant:${GRANT}`, `victual:read.base victual:stock victual-grant:${GRANT}`],
  );
});

test("a token for all reads is exchanged by the name it has, and asks for no narrower read scope", async () => {
  const token = await idp.mint({ scope: `victual:read.all victual-grant:${GRANT}` });
  await list(token);
  assert.equal((await result(await overview(token))).isError, undefined);
  assert.deepEqual(new Set(idp.state.exchanges.map(({ scope }) => scope)), new Set([`victual:read.all victual-grant:${GRANT}`]));

  const response = await call("consume_product", { product_id: 1, amount: 1 }, token);
  assert.match(response.headers.get("www-authenticate"), /scope="victual:read\.all victual:stock"$/);
});

test("the medications scope alone runs no tool, and is kept when more is asked for", async () => {
  const response = await overview(await idp.mint({ scope: `victual:read.medications victual-grant:${GRANT}` }));
  assert.equal(response.status, 403);
  assert.match(response.headers.get("www-authenticate"), /scope="victual:read\.base victual:read\.medications"$/);
});

test("the narrow read scope is preferred when a token has both", async () => {
  await overview(await idp.mint({ scope: `victual:read.base victual:read.all victual:read.medications victual-grant:${GRANT}` }));
  assert.deepEqual(idp.state.exchanges.map(({ scope }) => scope), [`victual:read.base victual-grant:${GRANT}`]);
});

// Inspect only tokens issued by the in-process test issuer.
function forwardedScope({ headers }) {
  return decodeJwt(headers.authorization.slice("Bearer ".length)).scope;
}

function barcodeRoutes(external = [200, { name: "Beans" }]) {
  const routes = victual.state.routes;
  routes.set("/api/stock/products/by-barcode/111", [200, { product: { id: 9, name: "Rice" } }]);
  routes.set("/api/stock/products/by-barcode/222", [400, { error_message: "Unknown barcode" }]);
  routes.set("/api/stock/barcodes/external-lookup/222", external);
}

test("lookup_barcode uses catalog consent only after a local miss and only for the external GET", async () => {
  barcodeRoutes();
  for (const read of ["victual:read.base", "victual:read.all"]) {
    const grant = " victual-grant:" + GRANT;
    const token = await idp.mint({ scope: read + " victual:shopping victual:catalog" + grant });
    const lookup = async (barcode) => (await result(await call("lookup_barcode", { barcode }, token))).structuredContent;
    assert.equal((await lookup("111")).found, "victual");
    assert.deepEqual(idp.state.exchanges.map((form) => form.scope), [read + grant]);
    assert.deepEqual(await lookup("222"), { found: "external", product: null, suggestion: { name: "Beans" } });
    assert.equal((await lookup("111")).found, "victual");
    const external = read + " victual:catalog" + grant;
    assert.deepEqual(idp.state.exchanges.splice(0).map((form) => form.scope), [read + grant, external]);
    assert.deepEqual(victual.state.requests.splice(0).map(forwardedScope), [
      "profile " + read + grant, "profile " + read + grant, "profile " + external, "profile " + read + grant,
    ]);
  }
});

test("lookup_barcode cannot add catalog consent to a read token", async () => {
  barcodeRoutes([403, {}]);
  const token = await idp.mint();
  const response = await call("lookup_barcode", { barcode: "222" }, token);
  assert.equal(response.status, 200);
  assert.equal(response.headers.get("www-authenticate"), null);
  const answer = await result(response);
  assert.equal(answer.isError, true);
  assert.equal(JSON.parse(answer.content[1].text).error, "forbidden");
  assert.equal(forwardedScope(victual.state.requests.at(-1)), "profile victual:read.base victual-grant:" + GRANT);
  assert.deepEqual(idp.state.exchanges.map((form) => form.scope), ["victual:read.base victual-grant:" + GRANT]);
  assert.deepEqual(victual.state.requests.map((r) => r.path), [
    "/api/stock/products/by-barcode/222", "/api/stock/barcodes/external-lookup/222",
  ]);
});

test("a failed second exchange stops the external request", async () => {
  barcodeRoutes();
  const token = await idp.mint({ scope: "victual:read.base victual:catalog victual-grant:" + GRANT });
  await result(await call("lookup_barcode", { barcode: "111" }, token));
  idp.state.answer = [400, { error: "invalid_scope" }];
  const answer = await result(await call("lookup_barcode", { barcode: "222" }, token));
  assert.equal(answer.isError, true);
  assert.match(answer.content[0].text, /could not be exchanged/);
  assert.equal(idp.state.exchanges.length, 2);
  assert.deepEqual(victual.state.requests.map((r) => r.path), [
    "/api/stock/products/by-barcode/111", "/api/stock/products/by-barcode/222",
  ]);
});

test("a handshake needs no exchange", async () => {
  const response = await rpc(
    { method: "initialize", params: { protocolVersion: "2025-11-25", capabilities: {}, clientInfo: { name: "t", version: "0" } } },
    bearer(await idp.mint()),
  );
  assert.equal(response.status, 200);
  assert.deepEqual(idp.state.exchanges, []);
});

test("tools/list shows what the user could reach with more scope", async () => {
  const { tools } = await result(await list(await idp.mint()));
  // create_product needs PRODUCTS_CREATE, which this user does not hold
  assert.deepEqual(tools.map(({ name }) => name), ["stock_overview", "add_to_shopping_list", "consume_product"]);
});

test("a call that needs more scope is a 403 naming the scopes, before anything is dispatched", async () => {
  const response = await call("consume_product", { product_id: 1, amount: 1 }, await idp.mint());
  assert.equal(response.status, 403);
  assert.equal(
    response.headers.get("www-authenticate"),
    'Bearer resource_metadata="http://localhost:3000/.well-known/oauth-protected-resource/mcp", error="insufficient_scope", ' +
      'error_description="the access token does not have the scope this tool needs", scope="victual:read.base victual:stock"',
  );
  assert.deepEqual(victual.state.requests.map(({ path }) => path), ["/api/user/capabilities"]);
});

test("a batch is refused as a whole when one of its calls needs more scope", async () => {
  const message = (id, name) => ({ jsonrpc: "2.0", id, method: "tools/call", params: { name, arguments: {} } });
  const response = await rpc([message(1, "stock_overview"), message(2, "add_to_shopping_list")], bearer(await idp.mint()));
  assert.equal(response.status, 403);
  assert.match(response.headers.get("www-authenticate"), /scope="victual:read.base victual:shopping"$/);
  assert.deepEqual(victual.state.requests.map(({ path }) => path), ["/api/user/capabilities"]);
});

test("a tool the user may not use is Victual's refusal, not a request for more scope", async () => {
  const response = await call("create_product", { name: "Rice", unit_id: 1, location_id: 1 }, await idp.mint());
  assert.equal(response.status, 200);
  assert.equal((await result(response)).isError, true);
});

test("tokens the issuer did not sign for this server are refused", async () => {
  const now = Math.floor(Date.now() / 1000);
  const good = await idp.mint();
  const [head, , signature] = good.split(".");
  const altered = Buffer.from(JSON.stringify({ iss: idp.issuer, sub: "mallory" })).toString("base64url");
  const cases = {
    "another audience": [await idp.mint({ aud: API_AUDIENCE }), /another audience/],
    "no audience": [await idp.mint({ aud: undefined }), /another audience|could not be verified/],
    "another issuer": [await idp.mint({ iss: "https://elsewhere.example" }), /another issuer/],
    "no issuer": [await idp.mint({ iss: undefined }), /another issuer/],
    "expired beyond the skew": [await idp.mint({ exp: now - 61 }), /has expired/],
    "not valid yet": [await idp.mint({ nbf: now + 90 }), /not valid yet/],
    "no expiry": [await idp.mint({ exp: undefined }), /has no expiry/],
    "algorithm none": [idp.forge("none"), /accepted algorithm/],
    "an HMAC with the public key": [idp.forge("HS256"), /accepted algorithm/],
    "the wrong algorithm for the key": [await idp.mint({}, { header: { alg: "ES256" }, key: idp.ecKey }), /could not be verified/],
    "an unknown key": [await idp.mint({}, { header: { kid: "gone" } }), /unknown key/],
    "a key for encryption": [await idp.mint({}, { header: { kid: "enc-1" } }), /unknown key/],
    "no key id": [await idp.mint({}, { header: { kid: undefined } }), /named key/],
    "an unknown critical extension": [good.replace(head, Buffer.from('{"alg":"RS256","kid":"rsa-1","crit":["x"],"x":1}').toString("base64url")), /could not be verified/],
    "altered claims": [`${head}.${altered}.${signature}`, /could not be verified/],
    "an ID token": [await idp.mint({ typ: "ID" }), /not an access token/],
    "no user": [await idp.mint({ sub: undefined }), /does not name/],
    "no grant": [await idp.mint({ victual_client: undefined }), /does not name/],
    "not a JWT": ["a.b.c", /malformed/],
    "too many parts": [`${good}.x`, /malformed/],
  };
  for (const [name, [token, message]] of Object.entries(cases)) {
    await check(name, async () => {
      const response = await overview(token);
      assert.match(response.headers.get("www-authenticate"), /error="invalid_token"/);
      await refused(response, 401, message);
      assert.deepEqual(idp.state.exchanges, []);
    });
  }
});

test("a token within the clock skew, an ES256 one and an RFC 9068 one are accepted", async () => {
  const now = Math.floor(Date.now() / 1000);
  for (const token of [
    await idp.mint({ exp: now - 30, nbf: now + 30 }),
    await idp.mint({}, { header: { alg: "ES256", kid: "ec-1" }, key: idp.ecKey }),
    await idp.mint({ typ: undefined }, { header: { typ: "at+jwt" } }),
  ]) {
    assert.equal((await overview(token)).status, 200);
  }
});

test("a token and a key together are refused, and a token in the key header is not forwarded", async () => {
  const token = await idp.mint();
  await refused(await rpc({ method: "tools/list" }, { ...bearer(token), "victual-api-key": "abc" }), 400, /not both/);
  await refused(await rpc({ method: "tools/list" }, { "victual-api-key": token }), 401, /Authorization header/);
});

test("a static key still works beside the tokens and causes no request to the issuer", async () => {
  victual.state.capabilities = { key_type: "mcp", read_only: false, permissions: EVERYTHING };
  const { tools } = await result(await list("abc"));
  assert.equal(tools.length, 3);
  assert.equal(victual.state.requests[0].headers["victual-api-key"], "abc");
  assert.equal(idp.state.keyFetches, 0);
});

// ADR-0055 gate C: the sidecar's own check of what the exchange returned
test("an exchanged token that is not what was asked for is never used", async () => {
  const cases = {
    "a wider one": [{ scope: `victual:read.base victual:stock victual-grant:${GRANT}` }, /not requested: victual:stock/],
    "one with another grant's scope": [{ scope: "victual:read.base victual-grant:slot-08" }, /not requested/],
    "another user's": [{ sub: "bob" }, /another user/],
    "another grant's": [{ victual_client: "slot-08" }, /another grant/],
    "one for another audience": [{ aud: MCP_AUDIENCE }, /another audience/],
    "one for a further audience": [{ aud: [API_AUDIENCE, MCP_AUDIENCE] }, /more audiences/],
    "one issued to another client": [{ azp: "assistant" }, /another client/],
    "an expired one": [{ exp: 1 }, /has expired/],
  };
  for (const [name, [claims, reason]] of Object.entries(cases)) {
    await check(name, async () => {
      idp.state.claims = claims;
      // The token itself holds the wider scope: what counts is what was requested
      const token = await idp.mint({ jti: name, scope: `victual:read.base victual:stock victual-grant:${GRANT}` });
      const response = await overview(token);
      assert.equal(response.headers.get("www-authenticate"), null);
      await refused(response, 502, /could not be exchanged/);
      assert.match(logged.join("\n"), reason);
    });
  }
});

test("a refused exchange asks for a new login only when the user's token is the reason", async () => {
  const cases = [
    [[400, { error: "invalid_request", error_description: "Invalid token" }], 401, /no longer accepts/],
    [[401, { error: "invalid_client" }], 502, /could not be exchanged/],
    [[400, { error: "invalid_scope" }], 502, /could not be exchanged/],
    [[200, { token_type: "Bearer" }], 502, /could not be exchanged/],
  ];
  for (const [answer, status, message] of cases) {
    await check(`${answer[0]} ${answer[1].error}`, async () => {
      idp.state.answer = answer;
      await refused(await overview(await idp.mint()), status, message);
    });
  }
  await check("and it is tried again next time", async () => {
    idp.state.answer = null;
    assert.equal((await overview(await idp.mint())).status, 200);
  });
});

test("an unreadable service-account token is a fault of the deployment", async () => {
  await rm(join(directory, "token"));
  await refused(await overview(await idp.mint()), 502, /could not be exchanged/);
  assert.match(logged.join("\n"), /service-account token could not be read/);
});

test("the service-account token is read again for each exchange", async () => {
  await overview(await idp.mint({ jti: "1" }));
  await writeFile(join(directory, "token"), "rotated");
  await overview(await idp.mint({ jti: "2" }));
  assert.deepEqual(idp.state.exchanges.map((form) => form.client_assertion), [ASSERTION, "rotated"]);
});

test("an issuer that cannot be reached is a 503, not a reason to log in again", async () => {
  idp.state.down = true;
  const response = await overview(await idp.mint());
  assert.equal(response.headers.get("www-authenticate"), null);
  assert.equal(response.headers.get("retry-after"), "60");
  await refused(response, 503, /signing keys/);
});

test("a token endpoint that fails after the keys were read is a 503 too", async () => {
  await overview(await idp.mint());
  victual.state.requests.length = 0;
  idp.state.down = true;
  // The stub's failure is an answer with a JSON object, so the connection itself has to go
  await idp.close();
  await refused(await overview(await idp.mint({ jti: "2" })), 503, /could not be reached/);
  await idp.close().catch(() => {});
});

test("a discovery document of another issuer, or with an address that may not be used, is refused", async () => {
  for (const discovery of [{ issuer: "https://elsewhere.example" }, { token_endpoint: "file:///etc/passwd" }, { jwks_uri: undefined }]) {
    idp.state.discovery = discovery;
    const issuer = new Issuer(config.oauth, createLogger("error"));
    await assert.rejects(issuer.findKey("rsa-1"), { status: 503 });
    assert.throws(() => issuer.tokenEndpoint(), { status: 503 });
  }
  idp.state.discovery = { token_endpoint: "http://idp.example/token" };
  const strict = new Issuer({ ...config.oauth, discoveryUrl: config.oauth.discoveryUrl }, createLogger("error"));
  assert.equal((await strict.findKey("rsa-1")).algorithm, "RS256"); // http is allowed when discovery was read over http
});

test("unknown keys cause one fetch a minute, and old keys are fetched again after an hour", async () => {
  let now = 0;
  const issuer = new Issuer(config.oauth, createLogger("error"), () => now);
  await Promise.all([issuer.findKey("gone"), issuer.findKey("gone"), issuer.findKey("rsa-1")]);
  for (let i = 0; i < 20; i++) assert.equal(await issuer.findKey(`gone-${i}`), null);
  assert.equal(idp.state.keyFetches, 1);

  now = 60_001;
  await issuer.findKey("gone");
  assert.equal(idp.state.keyFetches, 2);

  now += 3_600_001;
  assert.ok(await issuer.findKey("rsa-1"));
  assert.equal(idp.state.keyFetches, 3);

  // While the issuer is down the keys it had keep working, and an unknown one cannot be judged
  idp.state.down = true;
  now += 3_600_001;
  assert.ok(await issuer.findKey("rsa-1"));
  await assert.rejects(issuer.findKey("gone"), { status: 503 });
});

test("an account Victual does not accept is a 401 that says so", async () => {
  victual.state.capabilitiesStatus = 401;
  const response = await list(await idp.mint());
  assert.equal(response.status, 401);
  assert.match(response.headers.get("www-authenticate"), /error="invalid_token"/);
  assert.match((await response.json()).message, /administrator can check its link/);
});

// Read the same PHP table as the API without requiring PHP in the sidecar test job.
// Entries can be inline lists, named lists, or a combination of spread lists.
async function scopePermissions() {
  const php = await readFile(new URL("../../../services/OAuth/OAuthScopes.php", import.meta.url), "utf8");
  const table = /public const PERMISSIONS\s*=\s*\[([\s\S]*?)\];/.exec(php);
  assert.ok(table, "OAuthScopes::PERMISSIONS must be a scope table");
  const nameOf = new Map([...php.matchAll(/const (\w+) = '(victual:[^']+)'/g)].map(([, key, name]) => [key, name]));
  const lists = new Map([...php.matchAll(/private const (\w+)\s*=\s*\[([^\]]*)\];/g)].map(([, key, body]) => [key, body]));
  const confers = {};
  for (const [, scope, value] of table[1].matchAll(/self::(\w+)\s*=>\s*(self::\w+|\[[^\]]*\])/g)) {
    const expanded = value.replace(/self::(\w+)/g, (_, key) => {
      assert.ok(lists.has(key), `Unknown permission list ${key} in ${scope}`);
      return lists.get(key);
    });
    confers[nameOf.get(scope)] = [...expanded.matchAll(/User::PERMISSION_(\w+)/g)].map(([, name]) => name);
  }
  assert.deepEqual(new Set(Object.keys(confers)), new Set(SCOPES));
  return confers;
}

test("the base and medication read scopes are separate and together cover read.all", async () => {
  const confers = await scopePermissions();
  const base = confers[READ_SCOPE];
  const medications = confers[READ_MEDICATIONS_SCOPE];
  assert.ok(base.includes("STOCK_ENTRIES_READ"));
  assert.ok(base.every((name) => !name.startsWith("CONSUMPTION_") && name !== "STOCK_VIEW"));
  assert.deepEqual(new Set(medications), new Set([
    "CONSUMPTION_PRESETS_READ", "CONSUMPTION_SHARES_READ", "CONSUMPTION_REFILLS_READ",
    "CONSUMPTION_EVENTS_READ", "CONSUMPTION_MAPPINGS_READ",
  ]));
  assert.deepEqual(new Set(confers[READ_ALL_SCOPE]), new Set([...base, ...medications]));
});

test("every permission a tool names has the scope that Victual says confers it", async () => {
  const confers = await scopePermissions();
  const used = new Set(ALL_TOOLS.flatMap((tool) => [...permissionsOf(tool), ...(tool.optionalRead ? [tool.optionalRead] : [])]));
  assert.deepEqual(new Set(Object.keys(SCOPE_OF_PERMISSION)), used);
  for (const permission of used) assert.ok(confers[SCOPE_OF_PERMISSION[permission]].includes(permission), permission);
});

test("the client and the grant scope are the ones the realm defines", async () => {
  const recipe = JSON.parse(await readFile(new URL("../../../deploy/keycloak/adapter-recipe.json", import.meta.url), "utf8"));
  const realm = JSON.parse(await readFile(new URL("../../../deploy/keycloak/realm.json", import.meta.url), "utf8"));
  await overview(await idp.mint());
  const [{ client_id: client, scope }] = idp.state.exchanges;
  assert.equal(client, realm.registrationAdapter.sidecarClientId);
  assert.ok(scope.endsWith(`${recipe.grantScopePrefix}${GRANT}`));
});

// Independent of the tool declarations. A new tool must specify both its REST grants
// and the minimum scope set, even if its grants already occur on other tools.
const stock = ["STOCK_ENTRIES_READ", "PRODUCTS_READ", "QUANTITY_UNITS_READ"];
const details = [...stock, "PRODUCT_BARCODES_READ", "LOCATIONS_READ", "PRODUCT_SUBSTITUTIONS_READ"];
const read = ["victual:read.base"];
const booking = [...read, "victual:stock"];
const shopping = ["victual:shopping"];
const catalog = ["victual:catalog"];
const required = {
  stock_overview: [read, stock],
  expiring_soon: [read, stock],
  missing_products: [read, ["STOCK_ENTRIES_READ", "PRODUCTS_READ"]],
  find_product: [read, stock],
  shopping_list: [read, ["SHOPPING_LIST_ITEMS_READ", "PRODUCTS_READ", "QUANTITY_UNITS_READ"]],
  recipes_i_can_cook: [read, ["RECIPES_READ", "RECIPE_INGREDIENTS_READ", "RECIPE_NESTINGS_READ"]],
  list_locations: [read, ["LOCATIONS_READ"]],
  list_quantity_units: [read, ["QUANTITY_UNITS_READ"]],
  list_product_groups: [read, ["PRODUCT_GROUPS_READ"]],
  lookup_barcode: [read, details],
  recent_transactions: [read, ["STOCK_JOURNAL_READ", "PRODUCTS_READ", "QUANTITY_UNITS_READ"]],
  add_to_shopping_list: [shopping, ["SHOPPING_LIST_ITEMS_CREATE"]],
  consume_product: [booking, ["STOCK_CONSUME", "STOCK_ENTRIES_READ"]],
  purchase_product: [booking, ["STOCK_PURCHASE", "STOCK_ENTRIES_READ"]],
  inventory_product: [booking, ["STOCK_INVENTORY", ...details]],
  open_product: [booking, ["STOCK_OPEN", "STOCK_ENTRIES_READ"]],
  transfer_product: [booking, ["STOCK_TRANSFER", "STOCK_ENTRIES_READ"]],
  undo_transaction: [["victual:stock"], ["STOCK_BOOKINGS_UNDO"]],
  check_off_shopping_list_item: [shopping, ["SHOPPING_LIST_ITEMS_UPDATE"]],
  set_due_date: [booking, ["STOCK_ENTRIES_UPDATE", "STOCK_ENTRIES_READ"]],
  create_product: [catalog, ["PRODUCTS_CREATE"]],
  update_product: [catalog, ["PRODUCTS_UPDATE"]],
  create_location: [catalog, ["LOCATIONS_CREATE"]],
  create_quantity_unit: [catalog, ["QUANTITY_UNITS_CREATE"]],
  create_product_group: [catalog, ["PRODUCT_GROUPS_CREATE"]],
  add_barcode: [catalog, ["PRODUCT_BARCODES_CREATE"]],
};

test("each tool asks only for the scopes of its required operations", () => {
  assert.deepEqual(ALL_TOOLS.map((tool) => tool.name), Object.keys(required));
  for (const tool of ALL_TOOLS) {
    const [scopes, grants] = required[tool.name];
    assert.deepEqual(new Set(permissionsOf(tool)), new Set(grants), tool.name);
    assert.deepEqual(scopesOf(tool), scopes, tool.name);
  }
});

async function enableAllTools() {
  await sidecar.close();
  sidecar = buildServer({ ...config, MCP_ENABLED_TOOLS: Object.keys(required) });
  await sidecar.listen("127.0.0.1");
  base = "http://127.0.0.1:" + sidecar.httpServer.address().port;
}

const toolNames = async (credential) => (await result(await list(credential))).tools.map((tool) => tool.name);

test("all tools respect the key ceiling and OAuth lists only tools the user could reach", async () => {
  await enableAllTools();
  const token = await idp.mint();
  const all = [...new Set(Object.values(required).flatMap(([, grants]) => grants))];
  for (const missing of [null, ...all]) {
    const held = all.filter((name) => name !== missing);
    const expected = Object.keys(required).filter((name) => !required[name][1].includes(missing));
    victual.state.capabilities = { key_type: "mcp", read_only: false, permissions: held, user_permissions: all };
    assert.deepEqual(await toolNames("abc"), expected, "key without " + missing);
    victual.state.capabilities = { key_type: null, read_only: true, permissions: [], user_permissions: held };
    assert.deepEqual(await toolNames(token), expected, "user without " + missing);
  }
  victual.state.capabilities = { key_type: "mcp", read_only: true, permissions: all };
  assert.deepEqual(await toolNames("abc"), Object.keys(required).filter((name) => required[name][0].every((scope) => scope === READ_SCOPE)));
  victual.state.capabilities = { key_type: "mcp", read_only: false, permissions: ["STOCK_VIEW", "MASTER_DATA_ADD", "STOCK_EDIT"] };
  assert.deepEqual(await toolNames("abc"), []);
});

test("a scoped MCP key lists only its effective tools and tracks changes on the next probe", async () => {
  await enableAllTools();
  const permissions = ["LOCATIONS_READ", "STOCK_CONSUME", "STOCK_ENTRIES_READ"];
  victual.state.capabilities = { key_type: "mcp", read_only: false, scoped: true, permissions, user_permissions: permissions };
  assert.deepEqual(await toolNames("abc"), ["list_locations", "consume_product"]);

  victual.state.capabilities.read_only = true;
  assert.deepEqual(await toolNames("abc"), ["list_locations"]);

  // The owner loses the stock read required for the booking response.
  const remaining = ["LOCATIONS_READ", "STOCK_CONSUME"];
  victual.state.capabilities = { key_type: "mcp", read_only: false, scoped: true, permissions: remaining, user_permissions: remaining };
  assert.deepEqual(await toolNames("abc"), ["list_locations"]);
  victual.state.capabilities = { key_type: "mcp", read_only: false, scoped: true, permissions: [], user_permissions: [] };
  assert.deepEqual(await toolNames("abc"), []);
});

test("the five household roles see their own tools and only eligible calls ask for consent", async () => {
  await enableAllTools();
  // McpAuthTest checks these permissions against each role's real /api/user/capabilities response.
  const matrix = JSON.parse(await readFile(new URL("../fixtures/role-tools.json", import.meta.url), "utf8"));
  assert.deepEqual(matrix.flatMap((group) => group.tools).sort(), Object.keys(required).sort());
  assert.deepEqual(new Set(matrix.flatMap((group) => group.permissions)), new Set(Object.values(required).flatMap(([, grants]) => grants)));
  for (const role of ["ADMIN", "HOUSEHOLD_MANAGER", "ADULT", "CHILD", "GUEST"]) {
    await check(role, async () => {
      const groups = matrix.filter((group) => group.roles.includes(role));
      const permissions = groups.flatMap((group) => group.permissions);
      const expected = groups.flatMap((group) => group.tools).sort();
      const reads = expected.filter((name) => required[name][0].every((scope) => scope === READ_SCOPE));
      victual.state.capabilities = { key_type: "mcp", read_only: false, permissions };
      assert.deepEqual((await toolNames("abc")).sort(), expected);
      victual.state.capabilities.read_only = true;
      assert.deepEqual((await toolNames("abc")).sort(), reads);

      const token = await idp.mint();
      victual.state.capabilities = { key_type: null, read_only: true, permissions: [], user_permissions: permissions };
      assert.deepEqual((await toolNames(token)).sort(), expected);
      assert.equal((await result(await overview(token))).isError, undefined);
      for (const [name, args, scope] of [
        ["add_to_shopping_list", { product_id: 1 }, "victual:shopping"],
        ["purchase_product", { product_id: 1, amount: 1 }, "victual:stock"],
        ["create_location", { name: "Pantry" }, "victual:catalog"],
      ]) {
        victual.state.requests.length = 0;
        const response = await call(name, args, token);
        if (expected.includes(name)) {
          assert.equal(response.status, 403, name);
          assert.ok(response.headers.get("www-authenticate").endsWith(`scope="victual:read.base ${scope}"`), name);
          assert.deepEqual(victual.state.requests.map(({ path }) => path), ["/api/user/capabilities"]);
        } else {
          // Victual refuses the write. Asking for more scope cannot change the user's role.
          assert.equal(response.status, 200, name);
          assert.equal((await result(response)).isError, true, name);
        }
      }
    });
  }
});

test("write-only tokens reach the write route without a read challenge or name lookup", async () => {
  const args = { name: "Rice", location_id: 1, unit_id: 1 };
  for (const [scope, name, input, path] of [
    ["victual:shopping", "add_to_shopping_list", { product_id: 1 }, "/api/stock/shoppinglist/add-product"],
    ["victual:catalog", "create_product", args, "/api/objects/products"],
  ]) {
    const token = await idp.mint({ scope: scope + " victual-grant:" + GRANT });
    const response = await call(name, input, token);
    assert.equal(response.status, 200);
    // The stub refuses writes. The API's decision must reach the client as a tool error.
    assert.equal((await result(response)).isError, true);
    assert.deepEqual(victual.state.requests.splice(0).map((r) => [r.method, r.path]), [["POST", path]]);
    assert.equal(idp.state.exchanges.at(-1).scope, scope + " victual-grant:" + GRANT);
  }
  const scope = "victual:read.all victual:catalog victual-grant:" + GRANT;
  await result(await call("create_product", args, await idp.mint({ scope })));
  assert.equal(idp.state.exchanges.at(-1).scope, scope);
  assert.deepEqual(victual.state.requests.map((r) => r.method), ["GET", "POST"]);
});

test("a write challenge adds only the missing scope and keeps existing consent", async () => {
  const token = await idp.mint({ scope: "victual:stock victual-grant:" + GRANT });
  const response = await call("add_to_shopping_list", { product_id: 1 }, token);
  assert.equal(response.status, 403);
  assert.match(response.headers.get("www-authenticate"), /scope="victual:shopping victual:stock"$/);
  assert.deepEqual(victual.state.requests.map((r) => r.path), ["/api/user/capabilities"]);
});
