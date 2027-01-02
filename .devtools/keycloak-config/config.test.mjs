// Offline checks of the committed realm configuration (plan 43): no Keycloak is needed, so CI runs
// them on every pull request. `node --test .devtools/keycloak-config/config.test.mjs`
import assert from "node:assert/strict";
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { resolve } from "node:path";
import test from "node:test";
import { fileURLToPath } from "node:url";
import { loadRecipe, OWNER, OWNER_ATTR, pickSlot, reconcileAdapter, registrableScopes, SLOT_ATTR, slotNames } from "../../deploy/keycloak/adapter.mjs";
import { ConfigError, FORMAT, loadConfig } from "../../deploy/keycloak/lib/config.mjs";
import { consentForm } from "./consent.mjs";

import { clientRep } from "../../deploy/keycloak/reconcile.mjs";

const ROOT = resolve(fileURLToPath(import.meta.url), "../../..");
const REALM = resolve(ROOT, "deploy/keycloak/realm.json");
const V1 = resolve(ROOT, ".devtools/keycloak-config/fixtures/realm-v1.json");
// Client scopes Keycloak 26.8.4 creates in every realm; a configuration may reference them.
const BUILT_IN = ["acr", "address", "basic", "email", "kc-admin-api", "microprofile-jwt", "offline_access", "organization", "phone", "profile", "roles", "saml_organization", "service_account", "web-origins"];

/** The variables example.env names, with every value replaced by a harmless test value. */
function exampleVars() {
  const names = [...readFileSync(resolve(ROOT, "deploy/keycloak/example.env"), "utf8").matchAll(/^#?\s*([A-Z][A-Z0-9_]+)=/gm)].map((m) => m[1]);
  return Object.fromEntries(names.map((n) => [n, `test-${n.toLowerCase()}`]));
}

test("the upgrade fixture, licence inventory and live harness use the realm's Keycloak release", () => {
  const { keycloakVersion: version } = JSON.parse(readFileSync(REALM, "utf8"));
  assert.match(version, /^\d+\.\d+\.\d+$/);
  assert.equal(JSON.parse(readFileSync(V1, "utf8")).keycloakVersion, version);
  const harness = readFileSync(resolve(ROOT, ".devtools/keycloak-config/run.sh"), "utf8");
  assert.equal(harness.match(/^TAG=(.+)$/m)?.[1], version);
  const inventory = readFileSync(resolve(ROOT, `nix/licences/keycloak/keycloak-${version}-jars.tsv`), "utf8");
  assert.ok(inventory.includes(`\torg.keycloak\tkeycloak-services\t${version}\t`));
});

test("the live realm harness disables OpenTelemetry like the optimized image", () => {
  const harness = readFileSync(resolve(ROOT, ".devtools/keycloak-config/run.sh"), "utf8");
  assert.match(harness, /^\s*export KC_FEATURES_DISABLED=opentelemetry$/m);
});

const grantPage = (fields, action = "/consent?a=1&amp;b=2") => `
  <form action="/other"><input type="hidden" name="code" value="unrelated"></form>
  <div id="kc-oauth"><ul><li>Read stock</li><li>Read recipes</li></ul></div>
  <form method="POST" action="${action}">
    ${fields}
    <button name="accept">Yes</button><button name="cancel">No</button>
  </form>`;

test("the legacy consent form submits its own code and the selected button only", () => {
  const base = "https://issuer.example";
  assert.equal(consentForm('<form action="/login"><input name="username"></form>', base), null);
  const html = grantPage('<input value="test&#x3D;&amp;" name="code" type="hidden">');
  const { action, body } = consentForm(html, base, false);
  assert.equal(action, base + "/consent?a=1&b=2");
  assert.deepEqual([...body], [["code", "test=&"], ["cancel", "No"]]);
});

test("consent refuses a missing, visible, empty or ambiguous code and a foreign form target", () => {
  const base = "https://issuer.example";
  const field = '<input type="hidden" name="session_code" value="sample">';
  for (const invalid of ["", field.replace("hidden", "text"), field.replace("sample", ""), field + field,
    field + field.replace("session_code", "code")]) {
    assert.throws(() => consentForm(grantPage(invalid), base), /^Error: Invalid Keycloak consent field$/);
  }
  for (const target of ["//other.example", "https://["]) {
    assert.throws(() => consentForm(grantPage(field, target), base), /^Error: Invalid Keycloak consent form$/);
  }
});

test("both scripted browsers preserve the displayed scopes and submit the 26.8.4 session field", async (t) => {
  // Import the harness without reading a live instance's .work/secrets.env.
  const saved = process.env.ADMIN_PASS;
  process.env.ADMIN_PASS = "offline";
  t.after(() => { if (saved === undefined) delete process.env.ADMIN_PASS; else process.env.ADMIN_PASS = saved; });
  const { answerPages, browserLogin, KC, REDIRECT } = await import("./lib.mjs");
  const posts = [];
  t.mock.method(globalThis, "fetch", async (_url, init) => {
    if (init.method !== "POST") return new Response(grantPage('<input type="hidden" name="session_code" value="example">'));
    posts.push([...init.body]);
    const result = init.body.has("cancel") ? "error=access_denied" : "code=ok";
    return new Response(null, { status: 302, headers: { location: `${REDIRECT}?${result}` } });
  });
  const yes = await browserLogin({ clientId: "test" });
  const no = await browserLogin({ clientId: "test", accept: false });
  const followed = await answerPages(KC, REDIRECT, []);
  for (const result of [yes, no, followed]) assert.deepEqual(result.consent, ["Read stock", "Read recipes"]);
  assert.equal(yes.code, "ok");
  assert.equal(no.error, "access_denied");
  const accepted = [["session_code", "example"], ["accept", "Yes"]];
  assert.deepEqual(posts, [accepted, [["session_code", "example"], ["cancel", "No"]], accepted]);
});

test("the committed configuration loads with every example.env variable set", () => {
  const { config, used } = loadConfig(REALM, exampleVars());
  assert.equal(config.realm.realm, "victual");
  for (const n of used) assert.ok(n in exampleVars(), `${n} is used by realm.json but not listed in example.env`);
});

test("example.env as shipped is refused: every value is CHANGE-ME", () => {
  const env = Object.fromEntries(Object.keys(exampleVars()).map((n) => [n, "CHANGE-ME"]));
  assert.throws(() => loadConfig(REALM, env), (e) => e instanceof ConfigError && /CHANGE-ME/.test(e.message));
});

test("an unset variable refuses the configuration and names the variable", () => {
  const env = { ...exampleVars(), SCIM_CLIENT_SECRET: "" };
  assert.throws(() => loadConfig(REALM, env), (e) => e instanceof ConfigError && /SCIM_CLIENT_SECRET/.test(e.message));
});

test("the Entra ID template is included only when ENTRA_TENANT_ID is set", () => {
  const without = { ...exampleVars() };
  delete without.ENTRA_TENANT_ID;
  assert.ok(!loadConfig(REALM, without).config.identityProviders.some((i) => i.alias === "entra-id"));
  assert.ok(loadConfig(REALM, exampleVars()).config.identityProviders.some((i) => i.alias === "entra-id"));
});

/** True when the execution tree holds a deny step inside a condition on the role victual-local-login. */
const localOnly = (executions) => executions.some((e) => e.flow && ((e.requirement === "CONDITIONAL"
  && e.executions[0]?.config?.condUserRole === "victual-local-login" && e.executions[0].config.negate === "true"
  && e.executions[1]?.authenticator === "deny-access-authenticator" && e.executions[1].requirement === "REQUIRED") || localOnly(e.executions)));

test("the password form is limited to local accounts exactly when an upstream provider is configured", () => {
  for (const tenant of [undefined, "", "tenant"]) {
    const { config } = loadConfig(REALM, { ...exampleVars(), ENTRA_TENANT_ID: tenant });
    // The kubernetes provider authenticates workloads, not people.
    const upstream = config.identityProviders.some((i) => i.providerId !== "kubernetes");
    assert.equal(upstream, tenant === "tenant");
    const flow = (alias) => config.authenticationFlows.find((f) => f.alias === alias).executions;
    assert.equal(localOnly(flow("victual-browser")), upstream, `ENTRA_TENANT_ID ${tenant}`);
    assert.ok(localOnly(flow("victual-direct-grant")), "the direct grant is limited in both settings");
  }
});

test("the realm states its lockout and password policy", () => {
  const { realm } = loadConfig(REALM, exampleVars()).config;
  assert.equal(realm.bruteForceProtected, true);
  for (const k of ["failureFactor", "bruteForceStrategy", "waitIncrementSeconds", "maxFailureWaitSeconds", "maxDeltaTimeSeconds", "quickLoginCheckMilliSeconds", "minimumQuickLoginWaitSeconds"]) assert.ok(realm[k], `${k} is not set`);
  assert.match(realm.passwordPolicy, /^length\(15\) and /);
});

test("$when keeps or drops a list entry, and is refused anywhere it would be ignored", () => {
  const dir = mkdtempSync(resolve(tmpdir(), "victual-realm-"));
  /** Loads a minimal configuration with `extra` keys against `env`. */
  const load = (extra, env = {}) => {
    const file = resolve(dir, "realm.json");
    writeFileSync(file, JSON.stringify({ format: FORMAT, configVersion: 1, realm: { realm: "victual" }, ...extra }));
    return loadConfig(file, env).config;
  };
  try {
    const roles = { realmRoles: [{ name: "a" }, { $when: "FLAG", name: "b" }] };
    assert.deepEqual(load(roles).realmRoles, [{ name: "a" }]);
    assert.deepEqual(load(roles, { FLAG: "" }).realmRoles, [{ name: "a" }]);
    assert.deepEqual(load(roles, { FLAG: "x" }).realmRoles, [{ name: "a" }, { name: "b" }]);
    for (const extra of [
      { realmRoles: [{ $when: "", name: "b" }] },
      { realmRoles: [{ $when: ["FLAG"], name: "b" }] },
      { realmRoles: [{ $wen: "FLAG", name: "b" }] },
      { defaultRoles: { $when: "FLAG", absent: [] } },
    ]) for (const env of [{}, { FLAG: "x" }]) assert.throws(() => load(extra, env), ConfigError, JSON.stringify(extra));
  } finally { rmSync(dir, { recursive: true }); }
});

test("every client-scope reference names a declared or built-in scope", () => {
  for (const file of [REALM, V1]) {
    const { config } = loadConfig(file, exampleVars());
    const known = new Set([...BUILT_IN, ...config.clientScopes.map((s) => s.name)]);
    for (const c of config.clients) for (const n of [...(c.defaultClientScopes ?? []), ...(c.optionalClientScopes ?? [])]) assert.ok(known.has(n), `${file}: ${c.clientId} references ${n}`);
  }
});

test("no client is configured with a forbidden scope, the password grant or the implicit grant", () => {
  const { config } = loadConfig(REALM, exampleVars());
  for (const c of config.clients) {
    for (const n of [...(c.defaultClientScopes ?? []), ...(c.optionalClientScopes ?? [])]) assert.ok(!config.forbiddenClientScopes.includes(n), `${c.clientId} lists ${n}`);
    assert.equal(c.directAccessGrantsEnabled, false, `${c.clientId} has the password grant`);
    assert.equal(c.implicitFlowEnabled, false, `${c.clientId} has the implicit grant`);
  }
});

test("the adapter recipe the realm pins lists no forbidden scope", () => {
  const { config } = loadConfig(REALM, exampleVars());
  const recipe = loadRecipe(resolve(ROOT, "deploy/keycloak", config.registrationAdapter.recipe));
  const v = recipe.versions[recipe.version];
  for (const n of [...v.defaultScopes, ...v.optionalScopes]) assert.ok(!config.forbiddenClientScopes.includes(n), `recipe ${recipe.version} lists ${n}`);
});

test("the registration adapter can create clients and nothing else, and may register only known scopes", () => {
  const { config } = loadConfig(REALM, exampleVars());
  const adapter = config.clients.find((c) => c.clientId === "victual-registration-adapter");
  assert.deepEqual(adapter.serviceAccountClientRoles, { "realm-management": ["create-client"] });
  const recipe = loadRecipe(resolve(ROOT, "deploy/keycloak", config.registrationAdapter.recipe));
  const known = new Set([...BUILT_IN, ...config.clientScopes.map((s) => s.name), ...slotNames(recipe).map((n) => `${recipe.grantScopePrefix}${n}`)]);
  for (const n of registrableScopes(recipe)) assert.ok(known.has(n), `the recipe lists ${n}`);
  assert.ok(!registrableScopes(recipe).includes("victual-api-audience"));
});

test("a duplicate registration slot refuses both check and apply before any write", async () => {
  const recipe = loadRecipe(resolve(ROOT, "deploy/keycloak/adapter-recipe.json"));
  const kc = {
    async call(method, path) {
      assert.equal(method, "GET");
      assert.equal(path, "/clients?max=10000");
      return ["first", "second"].map((clientId) => ({
        clientId, attributes: { [OWNER_ATTR]: OWNER, [SLOT_ATTR]: "slot-01" },
      }));
    },
  };
  for (const check of [true, false]) {
    await assert.rejects(reconcileAdapter(kc, recipe, { check }), /slot-01: first, second/);
  }
});

test("a slot is offered once, stays quarantined after release, and an exhausted pool offers none", () => {
  const recipe = { slots: 2, slotQuarantineSeconds: 10 };
  assert.equal(pickSlot(recipe, [], 0), "slot-01");
  assert.equal(pickSlot(recipe, [{ slot: "slot-01", freedAt: null }], 0), "slot-02");
  const held = [{ slot: "slot-01", freedAt: 1000 }, { slot: "slot-02", freedAt: null }];
  assert.equal(pickSlot(recipe, held, 10_999), null);
  assert.equal(pickSlot(recipe, held, 11_000), "slot-01");
});

test("the consent screen shows the bundles, each with a text, and no other scope", () => {
  const { config } = loadConfig(REALM, exampleVars());
  const shown = config.clientScopes.filter((s) => s.displayOnConsentScreen);
  assert.deepEqual(shown.map((s) => s.name).sort(), ["victual:catalog", "victual:read.all", "victual:read.base", "victual:read.medications", "victual:shopping", "victual:stock"]);
  assert.equal(new Set(shown.map((s) => s.consentScreenText)).size, shown.length);
});

test("shopping consent covers whole lists as well as their items", () => {
  const { config } = loadConfig(REALM, exampleVars());
  const shopping = config.clientScopes.find((scope) => scope.name === "victual:shopping");
  assert.equal(shopping.consentScreenText, "Add, change and remove shopping lists and their items");
});

test("a client scope with inconsistent consent settings or an unknown key is refused", () => {
  const dir = mkdtempSync(resolve(tmpdir(), "victual-realm-"));
  /** Loads a minimal configuration holding one client scope with `extra` keys. */
  const load = (extra) => {
    const file = resolve(dir, "realm.json");
    writeFileSync(file, JSON.stringify({ format: FORMAT, configVersion: 1, realm: { realm: "victual" }, clientScopes: [{ name: "s", ...extra }] }));
    return loadConfig(file, {});
  };
  try {
    load({});
    load({ displayOnConsentScreen: true, consentScreenText: "Text" });
    for (const [extra, message] of [
      [{ displayOnConsentScreen: true }, /needs consentScreenText/],
      [{ displayOnConsentScreen: true, consentScreenText: " " }, /needs consentScreenText/],
      [{ consentScreenText: "Text" }, /needs displayOnConsentScreen/],
      [{ displayOnConsentScreen: "true", consentScreenText: "Text" }, /must be true or false/],
      [{ displayOnConsentScreen: true, consentScreenText: 1 }, /must be a string/],
      [{ displayOnConsentScren: true }, /unknown keys: displayOnConsentScren/],
    ]) assert.throws(() => load(extra), (e) => e instanceof ConfigError && message.test(e.message), JSON.stringify(extra));
  } finally { rmSync(dir, { recursive: true }); }
});

test("the configuration holds no literal secret", () => {
  const { config } = loadConfig(REALM, exampleVars());
  for (const c of config.clients.filter((x) => "secret" in x)) assert.match(c.secret, /^test-[a-z_]+_secret$/, `${c.clientId}'s secret is not a variable`);
});

test("only label workloads carry the service marker and keep a revoked client disabled", () => {
  const { config } = loadConfig(REALM, exampleVars());
  const names = ["victual-label-renderer", "victual-label-worker"];
  const marked = config.clients.filter((c) => c.protocolMappers?.some((m) => m.config["claim.name"] === "victual_service"));
  assert.deepEqual(marked.map((c) => c.clientId).sort(), names);
  for (const client of marked) {
    const mapper = client.protocolMappers.find((m) => m.config["claim.name"] === "victual_service");
    assert.equal(mapper.protocolMapper, "oidc-hardcoded-claim-mapper");
    assert.equal(mapper.config["jsonType.label"], "boolean");
    assert.equal(mapper.config["claim.value"], "true");
    assert.equal(mapper.config["access.token.claim"], "true");
    assert.equal(clientRep(config, client).enabled, true);
    assert.equal(clientRep(config, client, { enabled: false }).enabled, false);
    assert.equal(clientRep(config, client, { enabled: true }).enabled, true);
  }
  const login = config.clients.find((c) => c.clientId === "victual");
  assert.equal(clientRep(config, login, { enabled: false }).enabled, true);
});

test("the disabler has its own assertion, no Victual audience and no realm-wide grants", () => {
  const env = exampleVars();
  const { config } = loadConfig(REALM, env);
  const client = config.clients.find((c) => c.clientId === "victual-workload-disabler");
  assert.equal(client.clientAuthenticatorType, "federated-jwt");
  assert.equal(client.attributes["jwt.credential.issuer"], "kubernetes");
  assert.equal(client.attributes["jwt.credential.sub"], "system:serviceaccount:" + env.VICTUAL_NAMESPACE + ":victual-workload-disabler");
  assert.equal(client.attributes["standard.token.exchange.enabled"], "false");
  assert.equal(client.standardFlowEnabled, false);
  assert.equal(client.serviceAccountsEnabled, true);
  assert.equal(client.fullScopeAllowed, false);
  assert.deepEqual(client.defaultClientScopes, ["basic", "service_account", "kc-admin-api"]);
  assert.deepEqual(client.optionalClientScopes, []);
  assert.deepEqual(client.serviceAccountClientRoles, {});
  assert.deepEqual(client.serviceAccountRealmRoles ?? [], []);
});

test("only the two Admin REST clients receive the built-in admin scope", () => {
  const { config } = loadConfig(REALM, exampleVars());
  const admins = config.clients.filter((c) => c.defaultClientScopes.includes("kc-admin-api"));
  assert.deepEqual(admins.map((c) => c.clientId).sort(), ["victual-session-poller", "victual-workload-disabler"]);
  for (const client of config.clients) {
    assert.ok(!client.optionalClientScopes.includes("kc-admin-api"), client.clientId);
  }
});
