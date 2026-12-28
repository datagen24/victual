// Offline checks of the committed realm configuration (plan 43): no Keycloak is needed, so CI runs
// them on every pull request. `node --test .devtools/keycloak-config/config.test.mjs`
import assert from "node:assert/strict";
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { resolve } from "node:path";
import test from "node:test";
import { fileURLToPath } from "node:url";
import { loadRecipe, pickSlot, registrableScopes, slotNames } from "../../deploy/keycloak/adapter.mjs";
import { ConfigError, FORMAT, loadConfig } from "../../deploy/keycloak/lib/config.mjs";

const ROOT = resolve(fileURLToPath(import.meta.url), "../../..");
const REALM = resolve(ROOT, "deploy/keycloak/realm.json");
const V1 = resolve(ROOT, ".devtools/keycloak-config/fixtures/realm-v1.json");
// Client scopes Keycloak 26.8.1 creates in every realm; a configuration may reference them.
const BUILT_IN = ["acr", "address", "basic", "email", "microprofile-jwt", "offline_access", "organization", "phone", "profile", "roles", "saml_organization", "service_account", "web-origins"];

/** The variables example.env names, with every value replaced by a harmless test value. */
function exampleVars() {
  const names = [...readFileSync(resolve(ROOT, "deploy/keycloak/example.env"), "utf8").matchAll(/^#?\s*([A-Z][A-Z0-9_]+)=/gm)].map((m) => m[1]);
  return Object.fromEntries(names.map((n) => [n, `test-${n.toLowerCase()}`]));
}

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

test("a slot is offered once, stays quarantined after release, and an exhausted pool offers none", () => {
  const recipe = { slots: 2, slotQuarantineSeconds: 10 };
  assert.equal(pickSlot(recipe, [], 0), "slot-01");
  assert.equal(pickSlot(recipe, [{ slot: "slot-01", freedAt: null }], 0), "slot-02");
  const held = [{ slot: "slot-01", freedAt: 1000 }, { slot: "slot-02", freedAt: null }];
  assert.equal(pickSlot(recipe, held, 10_999), null);
  assert.equal(pickSlot(recipe, held, 11_000), "slot-01");
});

test("the consent screen shows the four bundles, each with a text, and no other scope", () => {
  const { config } = loadConfig(REALM, exampleVars());
  const shown = config.clientScopes.filter((s) => s.displayOnConsentScreen);
  assert.deepEqual(shown.map((s) => s.name).sort(), ["victual:catalog", "victual:read", "victual:shopping", "victual:stock"]);
  assert.equal(new Set(shown.map((s) => s.consentScreenText)).size, shown.length);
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
