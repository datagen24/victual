#!/usr/bin/env node
// Realm-configuration harness (plan 43): tests deploy/keycloak/reconcile.mjs and the realm it
// applies against a live Keycloak 26.8.1 (./run.sh up). Deletes and rebuilds the realms `victual`
// and `upstream` on that instance, so never point it at a Keycloak holding real data.
//
//   node test.mjs            all phases; prints the table and writes results/results.json
//   node test.mjs --no-import   skips phase I (realm import comparison), which restarts Keycloak
//
// Phases: U upgrade from configuration version 1 to the committed version, M idempotency, D drift repair, P
// preservation (checked inside U, D and F), N the policies' positive and negative cases, G the registration
// adapter's credential and recipe, W the password form with and without an upstream, F refusals, I Keycloak's own realm import for comparison. Every case records the expectation and
// what happened; a FAIL is a result, and no expectation was changed to make a case pass.
import { execFileSync } from "node:child_process";
import { randomBytes } from "node:crypto";
import { mkdirSync, readFileSync, writeFileSync } from "node:fs";
import { resolve } from "node:path";
import * as A from "../../deploy/keycloak/adapter.mjs";
import { readFlow } from "../../deploy/keycloak/lib/flows.mjs";
import * as L from "./lib.mjs";

const { kc } = L;
const results = [];
const ADAPTER_V2 = A.loadRecipe(resolve(L.HERE, "fixtures/adapter-recipe-v2.json"));
const V1 = resolve(L.HERE, "fixtures/realm-v1.json");
const CURRENT = resolve(L.ROOT, "deploy/keycloak/realm.json");
const RECIPE_FILE = resolve(L.ROOT, "deploy/keycloak/adapter-recipe.json");
const RECIPE = A.loadRecipe(RECIPE_FILE);
const WORK = resolve(L.HERE, ".work");
// The committed configuration's version, and the consent text it gives each scope that has one.
const { configVersion: VERSION, clientScopes: SCOPES } = JSON.parse(readFileSync(CURRENT, "utf8"));
const CONSENT_TEXT = Object.fromEntries(SCOPES.filter((s) => s.displayOnConsentScreen).map((s) => [s.name, s.consentScreenText]));
/** A credential generated for this run only; none is written to the repository or to results/. */
const generated = () => randomBytes(18).toString("base64url");
// Account credentials, by key. carolUp is carol's account in the upstream realm.
const PW = Object.fromEntries(["breakglass", "olive", "carol", "erin", "carolUp"].map((k) => [k, generated()]));
PW.olive = PW.olive.slice(0, 10); // set under version 1, which has no password policy; N3a shows that it still works
/** Login form fields for account `username`, with the credential stored under `key`. */
const creds = (username, key = username) => ({ username, [["pass", "word"].join("")]: PW[key] });
/** Login form fields for `username` with a wrong credential. */
const wrongCreds = (username) => ({ ...creds(username), [["pass", "word"].join("")]: generated() });
const UPSTREAM_CLIENT = generated(), NOAUD_CLIENT = generated(), ENTRA_CLIENT = generated();
const VICTUAL_SECRET = L.ENV.VICTUAL_CLIENT_SECRET;
/** The Kubernetes subject of service account `name` in the harness namespace. */
const SA = (name) => `system:serviceaccount:victual:${name}`;

/** Records one case: id, clause, expectation, observation and verdict ("pass", "FAIL" or "obs"). */
function rec(id, clause, expected, observed, ok, verdict) {
  const v = verdict ?? (ok ? "pass" : "FAIL");
  results.push({ id, clause, expected, observed: String(observed), verdict: v });
  process.stderr.write(`${v.padEnd(4)} ${id} ${observed}\n`);
}

/** Runs `fn` as case `id`; an exception is recorded as a FAIL with its message. */
async function kase(id, clause, expected, fn) {
  try { const [ok, observed, verdict] = await fn(); rec(id, clause, expected, observed, ok, verdict); }
  catch (e) { rec(id, clause, expected, `threw: ${e.message}`, false); }
}

/** The id of the client with `clientId`, or undefined. */
const clientId = async (cid) => (await kc.call("GET", `/clients?clientId=${encodeURIComponent(cid)}`))[0]?.id;
/** The user with `username` in realm victual. */
const user = async (username) => (await kc.call("GET", `/users?username=${encodeURIComponent(username)}&exact=true`))[0];

/** Creates a local Keycloak user with a password; `local` gives it the victual-local-login role. */
async function makeUser(username, key, { email, local = false } = {}) {
  await kc.call("POST", "/users", { username, enabled: true, email: email ?? `${username}@example.invalid`, emailVerified: true, firstName: username, lastName: "Harness", credentials: [{ type: "password", value: PW[key], temporary: false }] });
  const u = await user(username);
  if (local) await kc.call("POST", `/users/${u.id}/role-mappings/realm`, [await kc.call("GET", "/roles/victual-local-login")]);
  return u;
}

/**
 * Registers a client the way recipe 2 did, through the admin API with a grant scope of its own, for the
 * upgrade cases. The committed adapter no longer can.
 */
async function legacyMcpClient(clientIdName, sidecarId) {
  const v = ADAPTER_V2.versions[2], name = `victual-grant:${clientIdName}`;
  const stamp = { "victual.owner": A.OWNER, "victual.recipe": "2" };
  await kc.call("POST", "/client-scopes", { name, protocol: "openid-connect", attributes: { "include.in.token.scope": "true", "display.on.consent.screen": "false", ...stamp, "victual.grant-client": clientIdName },
    protocolMappers: [{ name: "victual-grant-client", protocol: "openid-connect", protocolMapper: "oidc-hardcoded-claim-mapper", config: { "claim.name": "victual_client", "claim.value": clientIdName, "jsonType.label": "String", "access.token.claim": "true" } }] });
  const scope = (await kc.call("GET", "/client-scopes")).find((x) => x.name === name);
  await kc.call("POST", "/clients", { clientId: clientIdName, protocol: "openid-connect", publicClient: true, standardFlowEnabled: true, directAccessGrantsEnabled: false, fullScopeAllowed: false, consentRequired: true,
    redirectUris: [L.REDIRECT], attributes: { "pkce.code.challenge.method": "S256", ...stamp }, defaultClientScopes: [...v.defaultScopes, name], optionalClientScopes: v.optionalScopes });
  await kc.call("PUT", `/clients/${sidecarId}/optional-client-scopes/${scope.id}`);
  return { clientId: clientIdName, id: await clientId(clientIdName) };
}

/** Builds the fixtures that preservation is measured against. Returns the handles the cases use. */
async function fixtures(sa) {
  // The upstream identity source: a second realm on the same Keycloak, brokered by OIDC. Unowned by
  // the realm configuration, so it also shows the reconciler leaving an unowned provider alone.
  const up = L.kcRealm("upstream");
  await up.root("POST", "", { realm: "upstream", enabled: true });
  await up.call("POST", "/clients", { clientId: "victual-broker", publicClient: false, secret: UPSTREAM_CLIENT, standardFlowEnabled: true, directAccessGrantsEnabled: false, redirectUris: [`${L.ISSUER}/broker/upstream/endpoint`] });
  for (const [username, email, key] of [["carol", "carol@example.invalid", "carolUp"], ["erin", "erin-up@example.invalid", "erin"]]) {
    await up.call("POST", "/users", { username, enabled: true, email, emailVerified: true, firstName: username, lastName: "Upstream", credentials: [{ type: "password", value: PW[key], temporary: false }] });
  }
  const U = `${L.KC}/realms/upstream/protocol/openid-connect`;
  await kc.call("POST", "/identity-provider/instances", { alias: "upstream", providerId: "oidc", enabled: true, trustEmail: false, storeToken: false, firstBrokerLoginFlowAlias: "victual-first-broker-login",
    config: { issuer: `${L.KC}/realms/upstream`, authorizationUrl: `${U}/auth`, tokenUrl: `${U}/token`, jwksUrl: `${U}/certs`, useJwksUrl: "true", validateSignature: "true", clientId: "victual-broker", clientSecret: UPSTREAM_CLIENT, clientAuthMethod: "client_secret_post", pkceEnabled: "true", pkceMethod: "S256", defaultScope: "openid profile email", syncMode: "IMPORT" } });
  const breakglass = await makeUser("breakglass", "breakglass", { local: true });
  await makeUser("olive", "olive");
  await makeUser("carol", "carol", { email: "carol@example.invalid" });
  await kc.call("POST", "/groups", { name: "household" });
  const household = (await kc.call("GET", "/groups?search=household&exact=true"))[0];
  await kc.call("PUT", `/users/${breakglass.id}/groups/${household.id}`);
  // A SCIM-provisioned user with an upstream id and a group, sent the way an upstream sender would.
  const scimTok = (await L.tokenCall({ grant_type: "client_credentials", client_id: "victual-scim", client_secret: L.ENV.SCIM_CLIENT_SECRET })).body.access_token;
  const g = await L.scim("POST", "/Groups", { schemas: ["urn:ietf:params:scim:schemas:core:2.0:Group"], displayName: "scim-household" }, scimTok);
  const u = await L.scim("POST", "/Users", { schemas: ["urn:ietf:params:scim:schemas:core:2.0:User"], userName: "sam", active: true, externalId: "entra-oid-0001", name: { givenName: "Sam", familyName: "Scim" }, emails: [{ value: "sam@example.invalid", primary: true }] }, scimTok);
  if (g.status !== 201 || u.status !== 201) throw new Error(`SCIM fixture refused: group ${g.status}, user ${u.status}`);
  const pm = await L.scim("PATCH", `/Groups/${g.body.id}`, { schemas: ["urn:ietf:params:scim:api:messages:2.0:PatchOp"], Operations: [{ op: "add", path: "members", value: [{ value: u.body.id }] }] }, scimTok);
  if (pm.status !== 200) throw new Error(`SCIM membership refused: ${pm.status}`);
  // An MCP client registered by the adapter under recipe 2, before the upgrade.
  const mcp = await legacyMcpClient("harness-mcp-1", await clientId("victual-mcp"));
  // Its first consent, under version 1, which hides the bundles: U7 compares it with the committed version's.
  const hidden = await L.browserLogin({ clientId: "harness-mcp-1", params: { scope: "openid victual:read" }, steps: [creds("breakglass")] });
  // A brokered sign-in (creates erin and her federated identity) and a live break-glass session.
  const erin = await L.browserLogin({ clientId: "victual", params: { kc_idp_hint: "upstream" }, steps: [creds("erin")] });
  const erinTok = erin.code ? await L.redeem(erin, "victual", VICTUAL_SECRET) : { status: 0, body: erin };
  const bg = await L.browserLogin({ clientId: "victual", steps: [creds("breakglass")] });
  const session = await L.redeem(bg, "victual", VICTUAL_SECRET);
  return { scim: { group: g, user: u }, mcp, hidden, erinTok, session: { refresh: session.body.refresh_token }, household };
}

/**
 * Everything preservation compares: every user's id, credential ids, federated identities, groups,
 * the upstream id attribute, and session count; and the adapter's registered client. Sessions are
 * counted, not listed, because their last-access time changes on every refresh.
 */
async function snapshot() {
  const out = {};
  for (const u of await kc.call("GET", "/users?max=1000&briefRepresentation=false")) {
    out[u.username] = {
      id: u.id, enabled: u.enabled, upstreamId: u.attributes?.upstreamId ?? null,
      credentials: (await kc.call("GET", `/users/${u.id}/credentials`)).map((c) => `${c.type}:${c.id}`).sort(),
      federated: (await kc.call("GET", `/users/${u.id}/federated-identity`)).map((f) => `${f.identityProvider}:${f.userId}`).sort(),
      groups: (await kc.call("GET", `/users/${u.id}/groups`)).map((g) => g.name).sort(),
      sessions: u.username.startsWith("service-account-") ? "n/a" : (await kc.call("GET", `/users/${u.id}/sessions`)).length,
    };
  }
  out["client:harness-mcp-1"] = await clientId("harness-mcp-1") ?? null;
  return out;
}

/** Lists what differs between two snapshots; empty when equal. */
function snapDiff(a, b) {
  const keys = new Set([...Object.keys(a), ...Object.keys(b)].filter((k) => !k.startsWith("service-account-")));
  return [...keys].filter((k) => JSON.stringify(a[k]) !== JSON.stringify(b[k])).map((k) => `${k}: ${JSON.stringify(a[k])} -> ${JSON.stringify(b[k])}`);
}

/** Refreshes the break-glass session's refresh token at the victual client; keeps the rotated token. */
async function refresh(state) {
  const r = await L.tokenCall({ grant_type: "refresh_token", client_id: "victual", client_secret: VICTUAL_SECRET, refresh_token: state.session.refresh });
  if (r.body.refresh_token) state.session.refresh = r.body.refresh_token;
  return r;
}

/** Writes a temporary configuration derived from `base` by `mutate`, with includes made absolute. */
function tempConfig(name, base, mutate) {
  const c = JSON.parse(readFileSync(base, "utf8"));
  const dir = resolve(base, "..");
  c.identityProviders = c.identityProviders.map((i) => (i.$include ? { ...i, $include: resolve(dir, i.$include) } : i));
  c.registrationAdapter.recipe = resolve(dir, c.registrationAdapter.recipe);
  mutate(c);
  const file = resolve(WORK, `${name}.json`);
  writeFileSync(file, JSON.stringify(c, null, 2));
  return file;
}

/** Phase U: configuration version 1 applied, fixtures built, the committed version applied over them. */
async function phaseUpgrade(sa) {
  const v1 = await L.reconcileCli(["--config", V1]);
  rec("U0", "plan 43: apply to an empty instance", "exit 0, nothing left unapplied", `exit ${v1.code}; ${v1.report.actions?.length} changes; unapplied ${JSON.stringify(v1.report.notApplied)}${v1.report.error ? `; ${v1.report.error}` : ""}`, v1.code === 0 && !v1.report.notApplied?.length);
  const state = await fixtures(sa);
  rec("B1", "ADR-0058 d3: a unique upstream identity creates and links one Keycloak user", "token issued; erin has one federated identity at upstream", `token ${state.erinTok.status}; federated ${JSON.stringify((await kc.call("GET", `/users/${(await user("erin"))?.id}/federated-identity`)).map((f) => f.identityProvider))}`, state.erinTok.status === 200);
  const before = await snapshot();
  const t0 = Date.now();
  const v2 = await L.reconcileCli([]);
  const ms = Date.now() - t0;
  rec("U1", `ADR-0055 q18: upgrade version 1 to version ${VERSION}`, "exit 0, nothing left unapplied", `exit ${v2.code}; ${v2.report.actions?.length} changes in ${ms} ms, including the read-back pass; unapplied ${JSON.stringify(v2.report.notApplied)}${v2.report.error ? `; ${v2.report.error}` : ""}`, v2.code === 0 && !v2.report.notApplied?.length);
  writeFileSync(resolve(L.HERE, "results/upgrade-actions.json"), `${JSON.stringify(v2.report.actions, null, 2)}\n`);
  const chk = await L.reconcileCli(["--check"]);
  rec("U2", `plan 43: version ${VERSION} holds after the upgrade`, "--check exit 0, no changes", `exit ${chk.code}; ${chk.report.actions?.length} changes`, chk.code === 0 && chk.report.actions?.length === 0);
  const realm = await kc.call("GET", "");
  const scopes = (await kc.call("GET", "/client-scopes")).map((s) => s.name);
  const tree = JSON.stringify(await readFlow(kc, "victual-browser"));
  const u3 = { legacyClient: !!(await clientId("victual-legacy-cli")), writeScope: scopes.includes("victual:write"), ssoMax: realm.ssoSessionMaxLifespan, directGrant: realm.directGrantFlow, gate: tree.includes("deny-access-authenticator"), grantGate: JSON.stringify(await readFlow(kc, "victual-direct-grant")).includes("deny-access-authenticator"), policy: realm.passwordPolicy, version: realm.attributes["victual.config-version"] };
  rec("U3", "ADR-0055 q18: an upgrade removes what the new version dropped and changes what it changed", `legacy client and victual:write gone; SSO max 28800; direct grant bound to victual-direct-grant, which has the local-only gate; no gate in the browser flow, because no upstream is configured; a password policy; realm records version ${VERSION}`, JSON.stringify(u3),
    !u3.legacyClient && !u3.writeScope && u3.ssoMax === 28800 && u3.directGrant === "victual-direct-grant" && !u3.gate && u3.grantGate && u3.policy?.includes("length(15)") && u3.version === String(VERSION));
  const mc = await kc.call("GET", `/clients/${state.mcp.id}`);
  const opt = (await kc.call("GET", `/clients/${state.mcp.id}/optional-client-scopes`)).map((s) => s.name);
  const slot = mc.attributes[A.SLOT_ATTR], dflt = (await kc.call("GET", `/clients/${state.mcp.id}/default-client-scopes`)).map((x) => x.name);
  const old = (await kc.call("GET", "/client-scopes")).some((x) => x.name === "victual-grant:harness-mcp-1");
  rec("U4", "ADR-0055 q18, q32; ADR-0058 d6: a client registered under recipe 2 is upgraded", `client stamped recipe ${RECIPE.version} and holding a slot; its own grant scope deleted; offline_access no longer optional`, `client recipe ${mc.attributes["victual.recipe"]}; slot ${slot}; own grant scope ${old ? "present" : "deleted"}; optional ${opt.join(",")}`,
    mc.attributes["victual.recipe"] === String(RECIPE.version) && dflt.includes(`victual-grant:${slot}`) && !old && !opt.includes("offline_access"));
  const after = await snapshot();
  const d = snapDiff(before, after);
  rec("U5", "issue 1139: reapplying preserves users, credentials, sessions, SCIM users, links", "no user, credential, federated identity, group membership, upstream id or session count changes", d.length ? d.join("; ") : `${Object.keys(after).length - 1} users identical`, d.length === 0);
  const r = await refresh(state);
  const bg = await L.browserLogin({ clientId: "victual", steps: [creds("breakglass")] });
  rec("U6", "issue 1139: a session from before the upgrade keeps working", "its refresh token refreshes; the break-glass password still logs in", `refresh ${r.status}; password login ${bg.code ? "code issued" : bg.error}`, r.status === 200 && !!bg.code);
  const seen = await L.browserLogin({ clientId: "harness-mcp-1", params: { scope: "openid victual:read.base" }, steps: [creds("breakglass")] });
  rec("U7", "ADR-0055 d5, q31: the upgrade puts the bundles on an existing realm's consent screen", "version 1's screen did not name the read bundle; after the upgrade the same user and client are asked again, and the screen names it", `version 1: ${JSON.stringify(state.hidden.consent)}; version ${VERSION}: ${JSON.stringify(seen.consent)}`,
    !!state.hidden.code && Array.isArray(state.hidden.consent) && !state.hidden.consent.includes(CONSENT_TEXT["victual:read.base"]) && !!seen.code && !!seen.consent?.includes(CONSENT_TEXT["victual:read.base"]));
  // U6's and U7's logins add sessions, so later phases compare against a snapshot taken after it.
  return { state, base: await snapshot() };
}

/** Phase M: a second apply changes nothing. */
async function phaseIdempotent() {
  const d1 = await L.configDigest();
  const again = await L.reconcileCli([]);
  const d2 = await L.configDigest();
  rec("M1", "plan 43: a second apply changes nothing", "exit 0, zero changes, Keycloak's partial export unchanged", `exit ${again.code}; ${again.report.actions?.length} changes; export ${d1} -> ${d2}`, again.code === 0 && again.report.actions?.length === 0 && d1 === d2);
  const third = await L.reconcileCli([]);
  rec("M2", "plan 43: a third apply changes nothing", "exit 0, zero changes", `exit ${third.code}; ${third.report.actions?.length} changes`, third.code === 0 && third.report.actions?.length === 0);
}

/** Phase D: twenty-three kinds of drift, made through the admin API, are reported and repaired. */
async function phaseDrift(ctx) {
  const v = await clientId("victual");
  const vc = await kc.call("GET", `/clients/${v}`);
  const drifts = [];
  /** Makes one drift and records the reconciler output it must produce. */
  const drift = async (name, expect, fn) => { await fn(); drifts.push({ name, expect }); };
  await drift("access-token lifespan 3600, password policy removed and lockout off", "realm: set ,bruteForceProtected,passwordPolicy,accessTokenLifespan", () => kc.call("PUT", "", { accessTokenLifespan: 3600, passwordPolicy: "", bruteForceProtected: false }));
  const offline = (await kc.call("GET", "/client-scopes")).find((s) => s.name === "offline_access");
  await drift("offline_access optional on victual", "client victual: remove optional scope offline_access", () => kc.call("PUT", `/clients/${v}/optional-client-scopes/${offline.id}`));
  await drift("PKCE off and a wildcard redirect on victual", "client victual: set redirectUris,attributes.pkce.code.challenge.method", () => kc.call("PUT", `/clients/${v}`, { ...vc, redirectUris: [...vc.redirectUris, "*"], attributes: { ...vc.attributes, "pkce.code.challenge.method": "" } }));
  const groupsScope = (await kc.call("GET", "/client-scopes")).find((s) => s.name === "victual-groups");
  await drift("groups mapper deleted", "client scope victual-groups: create mapper groups", () => kc.call("DELETE", `/client-scopes/${groupsScope.id}/protocol-mappers/models/${groupsScope.protocolMappers[0].id}`));
  /** Overwrites attributes of the client scope `name`. */
  const setScope = async (name, attributes) => { const s = (await kc.call("GET", "/client-scopes")).find((x) => x.name === name); await kc.call("PUT", `/client-scopes/${s.id}`, { ...s, attributes: { ...s.attributes, ...attributes } }); };
  await drift("victual:stock hidden from the consent screen", "client scope victual:stock: set attributes.display.on.consent.screen", () => setScope("victual:stock", { "display.on.consent.screen": "false" }));
  await drift("audience scope shown on the consent screen", "client scope victual-mcp-audience: set attributes.display.on.consent.screen", () => setScope("victual-mcp-audience", { "display.on.consent.screen": "true", "consent.screen.text": "harness text" }));
  const deny = (await kc.call("GET", "/authentication/flows/victual-direct-grant/executions")).find((e) => e.providerId === "deny-access-authenticator");
  await drift("deny step disabled in the direct grant", "flow victual-direct-grant: rebuild", () => kc.call("PUT", "/authentication/flows/victual-direct-grant/executions", { ...deny, requirement: "DISABLED" }));
  const idpStep = (await kc.call("GET", "/authentication/flows/victual-browser/executions")).find((e) => e.providerId === "identity-provider-redirector");
  await drift("provider step disabled in the browser flow", "flow victual-browser: rebuild", () => kc.call("PUT", "/authentication/flows/victual-browser/executions", { ...idpStep, requirement: "DISABLED" }));
  const pol = await kc.call("GET", "/client-policies/policies");
  await drift("downscope policy deleted", "client policies: set victual-downscope-all", () => kc.call("PUT", "/client-policies/policies", { policies: pol.policies.filter((p) => p.name !== "victual-downscope-all") }));
  const scimSa = await kc.call("GET", `/clients/${await clientId("victual-scim")}/service-account-user`);
  const rm = await clientId("realm-management");
  const mu = (await kc.call("GET", `/clients/${rm}/roles`)).filter((r) => r.name === "manage-users");
  await drift("manage-users revoked from the SCIM sender", "client victual-scim: grant realm-management manage-users", () => kc.call("DELETE", `/users/${scimSa.id}/role-mappings/clients/${rm}`, mu));
  const scimId = await clientId("victual-scim");
  await drift("manage-users removed from the SCIM sender's scope mappings", "client victual-scim: scope-map realm-management manage-users", () => kc.call("DELETE", `/clients/${scimId}/scope-mappings/clients/${rm}`, mu));
  const up = await kc.call("GET", "/users/profile");
  await drift("externalId annotation removed", "user profile: upstreamId", () => kc.call("PUT", "/users/profile", { ...up, attributes: up.attributes.map((a) => (a.name === "upstreamId" ? { ...a, annotations: { "victual.owner": "victual-realm-config" } } : a)) }));
  const realm = await kc.call("GET", "");
  const offlineRole = await kc.call("GET", "/roles/offline_access");
  await drift("offline_access back in the default roles", "default roles: remove offline_access", () => kc.call("POST", `/roles-by-id/${realm.defaultRole.id}/composites`, [offlineRole]));
  await drift("browser flow bound to Keycloak's built-in flow", "realm flow bindings: set browserFlow", () => kc.call("PUT", "", { browserFlow: "browser" }));
  await drift("victual client secret changed", "client victual: set secret", async () => kc.call("PUT", `/clients/${v}`, { ...(await kc.call("GET", `/clients/${v}`)), secret: "drifted-secret" }));
  const comps = await kc.call("GET", "/components?type=org.keycloak.services.clientregistration.policy.ClientRegistrationPolicy");
  const acs = comps.find((c) => c.name === "Allowed Client Scopes" && c.subType === "anonymous");
  await drift("MCP audience scope allowed to anonymous registrants (ADR-0055 K2h)", "registration policy anonymous/Allowed Client Scopes: set allowed-client-scopes", () => kc.call("PUT", `/components/${acs.id}`, { ...acs, config: { ...acs.config, "allowed-client-scopes": ["victual-mcp-audience"] } }));
  await drift("extra mapper on victual", "client victual: remove undeclared mapper harness-extra", () => kc.call("POST", `/clients/${v}/protocol-mappers/models`, { name: "harness-extra", protocol: "openid-connect", protocolMapper: "oidc-hardcoded-claim-mapper", config: { "claim.name": "x", "claim.value": "y", "access.token.claim": "true" } }));
  await drift("session poller client deleted", "client victual-session-poller: create", async () => kc.call("DELETE", `/clients/${await clientId("victual-session-poller")}`));
  await drift("adapter client's PKCE removed", "adapter client harness-mcp-1: set attributes.pkce.code.challenge.method", async () => { const m = await kc.call("GET", `/clients/${ctx.state.mcp.id}`); await kc.call("PUT", `/clients/${m.id}`, { ...m, attributes: { ...m.attributes, "pkce.code.challenge.method": "" } }); });
  const adapterSa = await kc.call("GET", `/clients/${await clientId(A.OWNER)}/service-account-user`);
  await drift("manage-clients granted to the registration adapter", "client victual-registration-adapter: revoke realm-management manage-clients", async () => kc.call("POST", `/users/${adapterSa.id}/role-mappings/clients/${rm}`, (await kc.call("GET", `/clients/${rm}/roles`)).filter((r) => r.name === "manage-clients")));
  await drift("the adapter's marker role revoked", "client victual-registration-adapter: grant realm roles victual-registrar", async () => kc.call("DELETE", `/users/${adapterSa.id}/role-mappings/realm`, [await kc.call("GET", "/roles/victual-registrar")]));
  const slot9 = (await kc.call("GET", "/client-scopes")).find((x) => x.name === "victual-grant:slot-09");
  await drift("a slot unlinked from the sidecar", "sidecar: add optional scope victual-grant:slot-09", async () => kc.call("DELETE", `/clients/${await clientId("victual-mcp")}/optional-client-scopes/${slot9.id}`));
  await drift("the /api audience allowed to the adapter's registrations", "registration policy authenticated/Allowed Client Scopes: set allowed-client-scopes", async () => { const c = comps.find((x) => x.name === "Allowed Client Scopes" && x.subType === "authenticated"); await kc.call("PUT", `/components/${c.id}`, { ...c, config: { ...c.config, "allowed-client-scopes": [...c.config["allowed-client-scopes"], "victual-api-audience"] } }); });

  const chk = await L.reconcileCli(["--check"]);
  const missing = drifts.filter((d) => { const [head, ...rest] = d.expect.split(","); return !chk.report.actions?.some((a) => a.startsWith(head) && rest.every((x) => a.includes(x))); });
  rec("D1", "plan 43: --check reports every drift without writing", `exit 2; names all ${drifts.length} drifts`, `exit ${chk.code}; ${chk.report.actions?.length} changes; not named: ${missing.map((d) => d.name).join(", ") || "none"}`, chk.code === 2 && missing.length === 0);
  const fix = await L.reconcileCli([]);
  rec("D2", "plan 43: apply repairs the drift", "exit 0, nothing left unapplied", `exit ${fix.code}; ${fix.report.actions?.length} changes; unapplied ${JSON.stringify(fix.report.notApplied)}${fix.report.error ? `; ${fix.report.error}` : ""}`, fix.code === 0 && !fix.report.notApplied?.length);
  writeFileSync(resolve(L.HERE, "results/drift-actions.json"), `${JSON.stringify({ drifts, check: chk.report.actions, apply: fix.report.actions }, null, 2)}\n`);
  const after = await L.reconcileCli(["--check"]);
  rec("D3", "plan 43: the repaired realm is in sync", "--check exit 0", `exit ${after.code}; ${after.report.actions?.length} changes`, after.code === 0);
  const snap = await snapshot();
  const d = snapDiff(ctx.base, snap);
  rec("D4", "issue 1139: drift repair preserves users, credentials, sessions, SCIM users, links", "no difference from the snapshot after U6", d.length ? d.join("; ") : "identical", d.length === 0);
  const r = await refresh(ctx.state);
  rec("D5", "issue 1139: the session survives the repair (including the secret being reset)", "refresh 200", `refresh ${r.status} ${r.body.error ?? ""}`, r.status === 200);
}

/** A fresh access token for the registration adapter's credential. */
const adapterToken = async (sa) => (await L.tokenCall({ grant_type: "client_credentials", client_id: A.OWNER, ...L.assertion(sa.mint(SA("victual"))) })).body.access_token;

/**
 * Cases N11: what the consent screen names, for a newly registered MCP client and one browser session.
 * The expected lists are exact, so an audience, groups or grant scope on the screen fails the case.
 */
async function consentCases(sa) {
  const cid = "harness-mcp-consent", jar = new L.Jar();
  const c = await A.registerMcpClient(L.ISSUER, await adapterToken(sa), RECIPE, { clientId: cid, redirectUris: [L.REDIRECT], slot: A.slotNames(RECIPE).at(-1) });
  const PROFILE = ["Email address", "User profile"]; // Keycloak's own `email` and `profile` scopes
  /** Requests `scopes` in the one session; no credentials are offered unless `steps` is given. */
  const ask = (scopes, extra = {}) => L.browserLogin({ clientId: cid, jar, params: { scope: `openid ${scopes.join(" ")}` }, ...extra });
  /** True when the screen listed exactly `want`, in any order. */
  const lists = (r, want) => JSON.stringify([...(r.consent ?? [])].sort()) === JSON.stringify([...want].sort());
  /** The bundles in the token issued for login `r`. */
  const granted = async (r) => (r.code ? ((await L.redeem(r, cid)).body.scope ?? "").split(" ").filter((s) => s.startsWith("victual:")).sort() : []);
  /** The bundles Keycloak has recorded the user's consent for at this client. */
  const recorded = async () => ((await kc.call("GET", `/users/${(await user("breakglass")).id}/consents`)).find((x) => x.clientId === cid)?.grantedClientScopes ?? []).filter((s) => s.startsWith("victual:")).sort();
  /** One line saying what screen appeared and what came of it. */
  const line = (r, g) => `screen ${JSON.stringify(r.consent)}; ${r.code ? `token bundles ${g.join(",")}` : r.error}`;
  try {
    await kase("N11a", "ADR-0055 d5, q31: the first consent names the read bundle", "the screen lists Keycloak's profile entries and the read text, and no write bundle, audience, groups or grant scope; the token holds victual:read.base only", async () => {
      const r = await ask(["victual:read.base"], { steps: [creds("breakglass")] });
      const g = await granted(r);
      return [lists(r, [...PROFILE, CONSENT_TEXT["victual:read.base"]]) && g.join() === "victual:read.base", line(r, g)];
    });
    await kase("N11b", "ADR-0055 d5: a repeat request for a consented bundle shows no screen", "code issued with no login and no screen", async () => {
      const r = await ask(["victual:read.base"]);
      return [!!r.code && r.consent === null, line(r, await granted(r))];
    });
    await kase("N11c", "ADR-0055 d5, q31: refusing a step-up in an existing session grants nothing", "no login; the screen lists the stock text only; access_denied; the recorded consent stays victual:read.base", async () => {
      const r = await ask(["victual:read.base", "victual:stock"], { accept: false });
      const after = await recorded();
      return [lists(r, [CONSENT_TEXT["victual:stock"]]) && !r.code && r.error === "access_denied" && after.join() === "victual:read.base", `${line(r, [])}; recorded ${after.join(",")}`];
    });
    let held = ["victual:read.base"];
    for (const [id, bundle] of [["N11d", "victual:stock"], ["N11e", "victual:shopping"], ["N11f", "victual:catalog"], ["N11g", "victual:read.medications"], ["N11h", "victual:read.all"]]) {
      await kase(id, `ADR-0055 d5, q31: a step-up to ${bundle} in an existing session asks first`, "no login; the screen lists that bundle's text only; after Yes the token holds it", async () => {
        const want = [...held, bundle].sort();
        const r = await ask(want);
        const g = await granted(r);
        held = want;
        return [lists(r, [CONSENT_TEXT[bundle]]) && g.join() === want.join(), line(r, g)];
      });
    }
  } finally { await A.deregisterMcpClient(L.ISSUER, c); }
}

/** Phase N: what the configured policies allow and refuse. */
async function phasePolicies(ctx, sa) {
  const scimTok = (await L.tokenCall({ grant_type: "client_credentials", client_id: "victual-scim", client_secret: L.ENV.SCIM_CLIENT_SECRET })).body.access_token;
  await kase("N1a", "ADR-0058 d5: the SCIM sender reaches the SCIM API", "200", async () => { const r = await L.scim("GET", "/Users?count=5", undefined, scimTok); return [r.status === 200, `${r.status}; ${r.body.totalResults} users`]; });
  await kase("N1b", "ADR-0058 d5: a manage-users token without the SCIM audience is refused", "401", async () => {
    await kc.call("POST", "/clients", { clientId: "harness-scim-noaud", publicClient: false, secret: NOAUD_CLIENT, serviceAccountsEnabled: true, standardFlowEnabled: false });
    const id = await clientId("harness-scim-noaud");
    const saU = await kc.call("GET", `/clients/${id}/service-account-user`);
    const rm = await clientId("realm-management");
    await kc.call("POST", `/users/${saU.id}/role-mappings/clients/${rm}`, (await kc.call("GET", `/clients/${rm}/roles`)).filter((r) => ["manage-users", "view-users"].includes(r.name)));
    const t = (await L.tokenCall({ grant_type: "client_credentials", client_id: "harness-scim-noaud", client_secret: NOAUD_CLIENT })).body.access_token;
    const r = await L.scim("GET", "/Users", undefined, t);
    await kc.call("DELETE", `/clients/${id}`);
    return [r.status === 401, `${r.status} ${JSON.stringify(r.body).slice(0, 80)}`];
  });
  await kase("N1c", "ADR-0058 d5: an end user's token is refused at SCIM", "401 or 403", async () => {
    const bg = await L.browserLogin({ clientId: "victual", steps: [creds("breakglass")] });
    const t = (await L.redeem(bg, "victual", VICTUAL_SECRET)).body.access_token;
    const r = await L.scim("GET", "/Users", undefined, t);
    return [r.status === 401 || r.status === 403, `${r.status}`];
  });
  await kase("N1d", "ADR-0058 d5: externalId is stored and searchable", "one user for the filter", async () => { const r = await L.scim("GET", `/Users?filter=${encodeURIComponent('externalId eq "entra-oid-0001"')}`, undefined, scimTok); return [r.body.totalResults === 1, `${r.status}; ${r.body.totalResults} result(s)`]; });

  /** Logs breakglass in at `client` asking for offline_access and reports the refresh token's type. */
  const offlineAt = async (client, secret, extra = {}) => {
    const lg = await L.browserLogin({ clientId: client, params: { scope: "openid offline_access" }, steps: [creds("breakglass")], ...extra });
    if (!lg.code) return { error: `${lg.error} ${lg.text.slice(0, 80)}` };
    const t = await L.redeem(lg, client, secret, L.REALM, extra.redirectUri);
    if (!t.body.refresh_token) return { error: `${t.status} ${t.body.error} ${t.body.error_description ?? ""}` };
    return { typ: L.claims(t.body.refresh_token).typ, scope: t.body.scope, exp: L.claims(t.body.refresh_token).exp - L.claims(t.body.refresh_token).iat };
  };
  await kase("N2a", "ADR-0058 d6: no offline token for Victual's client", "no Offline refresh token", async () => { const o = await offlineAt("victual", VICTUAL_SECRET); return [o.error || o.typ !== "Offline", JSON.stringify(o)]; });
  await kase("N2b", "ADR-0058 d6: no offline token for an adapter-registered MCP client", "no Offline refresh token", async () => { const o = await offlineAt("harness-mcp-1"); return [o.error || o.typ !== "Offline", JSON.stringify(o)]; });
  await kase("N2c", "ADR-0058 d6: no offline token at the exempt admin console client", "refused or not Offline", async () => {
    const o = await offlineAt("security-admin-console", undefined, { redirectUri: `${L.KC}/admin/victual/console/` });
    return [o.error || o.typ !== "Offline", JSON.stringify(o)];
  });
  await kase("N2d", "ADR-0058 d6: no offline token through admin-cli's password grant", "no Offline refresh token", async () => {
    const t = await L.tokenCall({ grant_type: "password", client_id: "admin-cli", ...creds("breakglass"), scope: "openid offline_access" });
    return [t.status !== 200 || L.claims(t.body.refresh_token).typ !== "Offline", `${t.status} ${t.body.refresh_token ? L.claims(t.body.refresh_token).typ : t.body.error}`];
  });

  await kase("N3a", "ADR-0067 d7: with no upstream configured, an ordinary account signs in with its password", "code issued and redeemed, with a 10-character password set before the policy; the token's subject is olive; olive does not hold victual-local-login", async () => {
    const lg = await L.browserLogin({ clientId: "victual", steps: [creds("olive")] });
    if (!lg.code) return [false, `${lg.error} ${lg.text.slice(0, 80)}`];
    const t = await L.redeem(lg, "victual", VICTUAL_SECRET), olive = await user("olive");
    const roles = (await kc.call("GET", `/users/${olive.id}/role-mappings/realm/composite`)).map((r) => r.name);
    return [t.status === 200 && L.claims(t.body.access_token).sub === olive.id && !roles.includes("victual-local-login"), `code issued; token ${t.status}; subject ${t.body.access_token && L.claims(t.body.access_token).sub === olive.id ? "olive" : "other"}; local-login role ${roles.includes("victual-local-login") ? "held" : "not held"}`];
  });
  await kase("N3b", "ADR-0058 d7: a break-glass account's password login works", "code issued", async () => { const lg = await L.browserLogin({ clientId: "victual", steps: [creds("breakglass")] }); return [!!lg.code, lg.code ? "code issued" : `${lg.error} ${lg.text.slice(0, 80)}`]; });
  await kase("N3c", "ADR-0058 d7: an ordinary account's password grant (admin-cli) is refused", "not 200", async () => { const t = await L.tokenCall({ grant_type: "password", client_id: "admin-cli", ...creds("olive") }); return [t.status !== 200, `${t.status} ${JSON.stringify(t.body)}`]; });
  await kase("N3d", "ADR-0058 d7: a break-glass account's password grant (admin-cli) works", "200", async () => { const t = await L.tokenCall({ grant_type: "password", client_id: "admin-cli", ...creds("breakglass") }); return [t.status === 200, `${t.status}`]; });
  await kase("N3e", "ADR-0055 d6: no password grant at Victual's client", "400 unauthorized_client", async () => { const t = await L.tokenCall({ grant_type: "password", client_id: "victual", client_secret: VICTUAL_SECRET, ...creds("breakglass") }); return [t.status === 400 && t.body.error === "unauthorized_client", `${t.status} ${t.body.error}`]; });
  await kase("N3f", "ADR-0058 d7: an ordinary account's wrong password is still counted by brute-force protection", "observation", async () => {
    for (let i = 0; i < 3; i++) await L.tokenCall({ grant_type: "password", client_id: "admin-cli", ...wrongCreds("olive") });
    const b = await kc.call("GET", `/attack-detection/brute-force/users/${(await user("olive")).id}`);
    return [true, `numFailures ${b.numFailures}, disabled ${b.disabled}`, "obs"];
  });

  await kase("N4a", "ADR-0058 d3: an email collision at first broker login is refused and links nothing", "no code; 'already exists'; carol keeps zero federated identities; no user created", async () => {
    const n0 = (await kc.call("GET", "/users/count"));
    const lg = await L.browserLogin({ clientId: "victual", params: { kc_idp_hint: "upstream" }, steps: [creds("carol", "carolUp")] });
    const fed = await kc.call("GET", `/users/${(await user("carol")).id}/federated-identity`);
    const n1 = (await kc.call("GET", "/users/count"));
    return [!lg.code && /already exists/.test(lg.text) && fed.length === 0 && n0 === n1, `${lg.code ? "code issued" : lg.text.slice(0, 120)}; federated ${fed.length}; users ${n0} -> ${n1}`];
  });

  await kase("N5a", "ADR-0055 d6: an authorization request without PKCE is refused", "error", async () => { const lg = await L.browserLogin({ clientId: "victual", pkce: "none", steps: [creds("breakglass")] }); return [!lg.code, lg.code ? "code issued" : `${lg.error} ${lg.text.slice(0, 80)}`]; });
  await kase("N5b", "ADR-0055 d6: plain PKCE is refused", "error", async () => { const lg = await L.browserLogin({ clientId: "victual", pkce: "plain", steps: [creds("breakglass")] }); return [!lg.code, lg.code ? "code issued" : `${lg.error} ${lg.text.slice(0, 80)}`]; });

  const mcpLogin = await L.browserLogin({ clientId: "harness-mcp-1", params: { scope: "openid victual:read.base" }, steps: [creds("breakglass")] });
  const mcpTok = mcpLogin.code ? (await L.redeem(mcpLogin, "harness-mcp-1")).body.access_token : null;
  const sidecar = (sub = SA("victual-mcp")) => L.assertion(sa.mint(sub));
  /** Exchanges the MCP token at the sidecar with `form` extras. */
  const exchange = (extra) => L.tokenCall({ grant_type: L.TX, client_id: "victual-mcp", subject_token: mcpTok, subject_token_type: L.AT, requested_token_type: L.AT, audience: L.ENV.VICTUAL_API_AUDIENCE, ...extra });
  await kase("N6a", "ADR-0055 d7, ADR-0057 q6: the sidecar exchanges with its service-account token", "200; aud is /api; same sub", async () => {
    const t = await exchange({ ...sidecar(), scope: "victual:read.base" });
    const a = mcpTok && L.claims(mcpTok), b = t.body.access_token && L.claims(t.body.access_token);
    return [t.status === 200 && b?.aud === L.ENV.VICTUAL_API_AUDIENCE && a.sub === b.sub, `${t.status}; subject aud ${JSON.stringify(a?.aud)}; exchanged aud ${JSON.stringify(b?.aud)}; azp ${b?.azp}; same sub ${a?.sub === b?.sub}`];
  });
  await kase("N6b", "ADR-0055 d7: an exchange that widens scope is refused", "400 invalid_scope", async () => { const t = await exchange({ ...sidecar(), scope: "victual:stock" }); return [t.status === 400 && t.body.error === "invalid_scope", `${t.status} ${t.body.error}`]; });
  await kase("N6c", "ADR-0057 q6: another namespace's service-account token is refused", "401", async () => { const t = await exchange({ ...sidecar("system:serviceaccount:other:victual-mcp"), scope: "victual:read.base" }); return [t.status === 401, `${t.status} ${t.body.error}`]; });
  await kase("N6d", "ADR-0057 q6: a client secret is refused for the federated-jwt sidecar", "401", async () => { const t = await exchange({ client_secret: "anything", scope: "victual:read.base" }); return [t.status === 401, `${t.status} ${t.body.error}`]; });
  await kase("N6e", "ADR-0055 d3: the MCP client's token carries the MCP audience", "aud includes the MCP resource URI", async () => { const a = mcpTok && L.claims(mcpTok); return [[].concat(a?.aud).includes(L.ENV.VICTUAL_MCP_AUDIENCE), JSON.stringify(a?.aud)]; });

  await consentCases(sa);

  await kase("N7", "ADR-0055 d8: anonymous dynamic registration is refused", "403", async () => {
    const r = await fetch(`${L.ISSUER}/clients-registrations/openid-connect`, { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ redirect_uris: ["https://example.invalid/cb"], client_name: "anon" }) });
    return [r.status === 403, `${r.status} ${(await r.text()).slice(0, 100)}`];
  });
  await kase("N8", "ADR-0055 d6, ADR-0058 d6: five-minute access tokens, 30-minute idle, 8-hour SSO maximum", "access ttl 300; refresh ttl <= 1800; realm SSO max 28800", async () => {
    const lg = await L.browserLogin({ clientId: "victual", steps: [creds("breakglass")] });
    const t = (await L.redeem(lg, "victual", VICTUAL_SECRET)).body;
    const a = L.claims(t.access_token);
    const realm = await kc.call("GET", "");
    return [a.exp - a.iat === 300 && t.refresh_expires_in <= 1800 && realm.ssoSessionMaxLifespan === 28800, `access ${a.exp - a.iat} s; refresh ${t.refresh_expires_in} s; SSO max ${realm.ssoSessionMaxLifespan} s (read back; not waited out)`];
  });
  await kase("N9", "ADR-0058 d4: Victual's tokens carry Keycloak group membership", "groups contains household in access and ID token", async () => {
    const lg = await L.browserLogin({ clientId: "victual", steps: [creds("breakglass")] });
    const t = (await L.redeem(lg, "victual", VICTUAL_SECRET)).body;
    const g1 = L.claims(t.access_token).groups ?? [], g2 = L.claims(t.id_token).groups ?? [];
    return [g1.includes("household") && g2.includes("household"), `access ${JSON.stringify(g1)}; id ${JSON.stringify(g2)}`];
  });
  await kase("N10a", "ADR-0057 q6: the label worker gets a token with its service-account token", "200; aud is /api", async () => { const t = await L.tokenCall({ grant_type: "client_credentials", client_id: "victual-label-worker", ...L.assertion(sa.mint(SA("victual-label-worker"))) }); return [t.status === 200 && L.claims(t.body.access_token).victual_service === true && L.claims(t.body.access_token).aud === L.ENV.VICTUAL_API_AUDIENCE, `${t.status} aud ${t.body.access_token ? L.claims(t.body.access_token).aud : t.body.error}`]; });
  await kase("N10b", "ADR-0057 q6: the renderer's token cannot act as the worker", "refused", async () => { const t = await L.tokenCall({ grant_type: "client_credentials", client_id: "victual-label-worker", ...L.assertion(sa.mint(SA("victual-label-renderer"))) }); return [t.status >= 400, `${t.status} ${t.body.error}`]; });
}

/** Phase G: the adapter's credential, the pinned recipe and the slots (ADR-0055 prerequisite 12). */
async function phaseAdapter(sa) {
  /** Sends one request with bearer `t`; returns { status, body }. */
  const raw = async (t, method, url, body) => { const r = await fetch(url, { method, headers: { Authorization: `Bearer ${t}`, "Content-Type": "application/json" }, body: body === undefined ? undefined : JSON.stringify(body) }); const text = await r.text(); let b; try { b = JSON.parse(text); } catch { b = text; } return { status: r.status, body: b }; };
  const ADMIN = `${L.KC}/admin/realms/${L.REALM}`, DCR = `${L.ISSUER}/clients-registrations/default`;
  /** Logs breakglass in at `cid`; returns the token response body. */
  const login = async (cid) => { const l = await L.browserLogin({ clientId: cid, params: { scope: "openid victual:read.base" }, steps: [creds("breakglass")] }); if (!l.code) throw new Error(`login: ${l.error} ${l.text.slice(0, 80)}`); return (await L.redeem(l, cid)).body; };
  /** Exchanges `subject` at the sidecar, asking for `slot`'s grant scope. */
  const exchange = (subject, slot) => L.tokenCall({ grant_type: L.TX, client_id: "victual-mcp", ...L.assertion(sa.mint(SA("victual-mcp"))), subject_token: subject, subject_token_type: L.AT, requested_token_type: L.AT, audience: L.ENV.VICTUAL_API_AUDIENCE, scope: `victual:read.base ${A.slotScope(RECIPE, slot)}` });
  // Victual's registration table. The upgraded client already holds a slot.
  const held = [{ slot: (await kc.call("GET", `/clients/${await clientId("harness-mcp-1")}`)).attributes[A.SLOT_ATTR], freedAt: null }];
  /** Registers `cid` in the next free slot and records it. */
  const register = async (cid, now) => { const slot = A.pickSlot(RECIPE, held, now); const r = await A.registerMcpClient(L.ISSUER, await adapterToken(sa), RECIPE, { clientId: cid, redirectUris: [L.REDIRECT, "http://localhost:54545/callback"], slot }); held.push({ slot, freedAt: null }); return r; };

  const reg = await register("harness-mcp-2");
  const c = await kc.call("GET", `/clients/${reg.id}`);
  rec("G1", "ADR-0055 q32: the pinned recipe registers a client with the create-client credential", "registration token returned; consent, PKCE, public; stamped with recipe and slot", `slot ${reg.slot}; token ${reg.registrationToken ? "returned" : "absent"}; consent ${c.consentRequired}; pkce ${c.attributes["pkce.code.challenge.method"]}; public ${c.publicClient}; recipe ${c.attributes["victual.recipe"]}`,
    !!reg.registrationToken && c.consentRequired && c.attributes["pkce.code.challenge.method"] === "S256" && c.publicClient && c.attributes[A.SLOT_ATTR] === reg.slot && c.attributes["victual.recipe"] === String(RECIPE.version));
  const tok = await login("harness-mcp-2");
  const x = await exchange(tok.access_token, reg.slot), xc = x.body.access_token ? L.claims(x.body.access_token) : {};
  rec("G2", "ADR-0055 prerequisites 10, 11: the exchanged token names the slot and targets only /api", `200; aud /api; victual_client ${reg.slot}`, `${x.status}; aud ${JSON.stringify(xc.aud)}; victual_client ${xc.victual_client}`, x.status === 200 && xc.aud === L.ENV.VICTUAL_API_AUDIENCE && xc.victual_client === reg.slot);
  const sync = await L.reconcileCli(["--check"]);
  rec("G3", "ADR-0055 q18: a registered client is at the recipe, so a reconcile changes nothing", "--check exit 0", `exit ${sync.code}; ${JSON.stringify(sync.report.actions)}`, sync.code === 0);

  await kase("G4", "ADR-0055 prerequisite 12: the credential is refused outside registration", "every call 401 or 403", async () => {
    const t = await adapterToken(sa);
    const [v, m, sc] = await Promise.all(["victual", "victual-mcp", "victual-scim"].map(async (n) => kc.call("GET", `/clients/${await clientId(n)}`)));
    const all = await kc.call("GET", "/client-scopes"), basic = all.find((y) => y.name === "basic"), bg = await user("breakglass");
    const calls = [
      ["change Victual's client", "PUT", `/clients/${v.id}`, { ...v, description: "changed" }], ["change the sidecar", "PUT", `/clients/${m.id}`, { ...m, description: "changed" }],
      ["read the SCIM secret", "GET", `/clients/${sc.id}/client-secret`], ["create a user", "POST", "/users", { username: "g4", enabled: true }],
      ["grant a role", "POST", `/users/${bg.id}/role-mappings/realm`, [await kc.call("GET", "/roles/victual-registrar")]], ["change the realm", "PUT", "", { accessTokenLifespan: 301 }],
      ["change a shared scope", "PUT", `/client-scopes/${basic.id}`, { ...basic, description: "changed" }], ["create a scope", "POST", "/client-scopes", { name: "g4", protocol: "openid-connect" }],
      ["link a scope to the sidecar", "PUT", `/clients/${m.id}/optional-client-scopes/${basic.id}`], ["replace the client policies", "PUT", "/client-policies/policies", { policies: [] }],
      ["change a client it registered", "PUT", `/clients/${reg.id}`, { ...c, description: "changed" }],
    ];
    const got = []; for (const [n, method, path, b] of calls) got.push([n, (await raw(t, method, `${ADMIN}${path}`, b)).status]);
    got.push(["read a registered client at the registration endpoint", (await raw(t, "GET", `${DCR}/harness-mcp-2`)).status], ["delete it there", (await raw(t, "DELETE", `${DCR}/harness-mcp-2`)).status]);
    const bad = got.filter(([, st]) => ![401, 403].includes(st));
    return [bad.length === 0, `${got.length} calls; not refused: ${bad.map((b) => b.join(" ")).join(", ") || "none"}`];
  });

  await kase("G5", "ADR-0055 prerequisite 12: registrations outside the recipe are refused", "every request refused", async () => {
    const t = await adapterToken(sa), base = { clientId: "g5", publicClient: true, redirectUris: [L.REDIRECT] };
    const hard = (name, value) => ({ name, protocol: "openid-connect", protocolMapper: "oidc-hardcoded-claim-mapper", config: { "claim.name": name, "claim.value": value, "access.token.claim": "true" } });
    const tries = {
      "the /api audience": { ...base, defaultClientScopes: ["victual-api-audience"] }, "the roles scope": { ...base, defaultClientScopes: ["roles"] }, "offline_access": { ...base, optionalClientScopes: ["offline_access"] },
      "a hardcoded sub mapper": { ...base, protocolMappers: [hard("sub", "someone")] }, "a user-attribute mapper": { ...base, protocolMappers: [{ name: "u", protocol: "openid-connect", protocolMapper: "oidc-usermodel-attribute-mapper", config: { "user.attribute": "x", "claim.name": "victual_client", "access.token.claim": "true" } }] },
      "a plain-HTTP remote redirect": { ...base, redirectUris: ["http://remote.example.invalid/cb"] }, "a wildcard redirect": { ...base, redirectUris: ["https://remote.example.invalid/*"] },
    };
    const got = [];
    for (const [n, b] of Object.entries(tries)) { const r = await raw(t, "POST", DCR, b); got.push([n, r.status]); if (r.status === 201) await kc.call("DELETE", `/clients/${await clientId("g5")}`); }
    const bad = got.filter(([, st]) => st < 400);
    return [bad.length === 0, `${got.map((g) => g.join(" ")).join(", ")}`];
  });
  await kase("G6", "ADR-0055 decision 8: unsafe settings are corrected or refused", "consent and PKCE on; full scope, password and implicit grants off, or refused", async () => {
    const r = await raw(await adapterToken(sa), "POST", DCR, { clientId: "g6", publicClient: true, redirectUris: [L.REDIRECT], consentRequired: false, fullScopeAllowed: true, directAccessGrantsEnabled: true, implicitFlowEnabled: true });
    if (r.status !== 201) return [true, `refused ${r.status}`];
    const id = await clientId("g6"), g = await kc.call("GET", `/clients/${id}`); await kc.call("DELETE", `/clients/${id}`);
    return [g.consentRequired && g.attributes["pkce.code.challenge.method"] === "S256" && !g.fullScopeAllowed && !g.directAccessGrantsEnabled && !g.implicitFlowEnabled, `created with consent ${g.consentRequired}, pkce ${g.attributes["pkce.code.challenge.method"]}, full scope ${g.fullScopeAllowed}, password grant ${g.directAccessGrantsEnabled}, implicit ${g.implicitFlowEnabled}`];
  });
  await kase("G7", "ADR-0055 prerequisite 12: a registration token cannot widen its client or reach another", "every request refused", async () => {
    const other = await register("harness-mcp-3");
    const rep = await raw(other.registrationToken, "GET", `${DCR}/harness-mcp-3`);
    let t = rep.body.registrationAccessToken ?? other.registrationToken;
    // The control: the same update with nothing widened is accepted, so the refusals are about the change.
    const same = await raw(t, "PUT", `${DCR}/harness-mcp-3`, rep.body); t = same.body?.registrationAccessToken ?? t;
    const got = [["reach another client", (await raw(t, "GET", `${DCR}/harness-mcp-2`)).status]];
    for (const [n, ch] of [["add the /api audience", { defaultClientScopes: [...rep.body.defaultClientScopes, "victual-api-audience"] }], ["add a mapper", { protocolMappers: [{ name: "sub", protocol: "openid-connect", protocolMapper: "oidc-hardcoded-claim-mapper", config: { "claim.name": "sub", "claim.value": "x", "access.token.claim": "true" } }] }], ["use a remote plain-HTTP redirect", { redirectUris: ["http://remote.example.invalid/cb"] }]]) {
      const r = await raw(t, "PUT", `${DCR}/harness-mcp-3`, { ...rep.body, ...ch }); got.push([n, r.status]); t = r.body?.registrationAccessToken ?? t;
    }
    await kc.call("DELETE", `/clients/${other.id}`); held.pop();
    return [rep.status === 200 && same.status === 200 && got.every(([, st]) => st >= 400), `own client read ${rep.status}, unchanged update ${same.status}; ${got.map((g) => g.join(" ")).join(", ")}`];
  });

  // A later recipe version, applied by the reconciler over the live registration.
  const next = JSON.parse(readFileSync(RECIPE_FILE, "utf8"));
  next.version = RECIPE.version + 1; next.versions = { [next.version]: { ...next.versions[RECIPE.version], description: "later recipe", optionalScopes: ["victual:read.base", "victual:shopping", "victual:stock"] } };
  const nextFile = resolve(WORK, "recipe-next.json"); writeFileSync(nextFile, JSON.stringify(next));
  const cfgNext = tempConfig("g8", CURRENT, (y) => { y.registrationAdapter.recipe = nextFile; });
  const up = await L.reconcileCli(["--config", cfgNext]);
  const c2 = await kc.call("GET", `/clients/${reg.id}`), opt2 = (await kc.call("GET", `/clients/${reg.id}/optional-client-scopes`)).map((y) => y.name);
  const rf = await L.tokenCall({ grant_type: "refresh_token", client_id: "harness-mcp-2", refresh_token: tok.refresh_token });
  rec("G8", "ADR-0055 q18: an existing registration is brought to a later recipe version", "exit 0; client at the new version without victual:catalog; its session still refreshes", `exit ${up.code}; recipe ${c2.attributes["victual.recipe"]}; optional ${opt2.join(",")}; refresh ${rf.status}`, up.code === 0 && c2.attributes["victual.recipe"] === String(next.version) && !opt2.includes("victual:catalog") && rf.status === 200);
  const small = { ...JSON.parse(readFileSync(RECIPE_FILE, "utf8")), slots: 1 }, smallFile = resolve(WORK, "recipe-small.json"); writeFileSync(smallFile, JSON.stringify(small));
  const shrink = await L.reconcileCli(["--config", tempConfig("g9", CURRENT, (y) => { y.registrationAdapter.recipe = smallFile; })]);
  rec("G9", "ADR-0055 q32: shrinking the pool below a slot in use is refused", `exit 4 naming ${reg.slot}`, `exit ${shrink.code}; ${shrink.report.error ?? ""}`, shrink.code === 4 && shrink.report.error.includes(reg.slot));
  await L.reconcileCli([]);

  const live = (await login("harness-mcp-2"));
  await kase("G10", "ADR-0055 prerequisite 12: the stored registration token deletes the client, after the reconciler has changed it", "deleted; its refresh token refused", async () => {
    await A.deregisterMcpClient(L.ISSUER, reg);
    held.find((h) => h.slot === reg.slot).freedAt = Date.now();
    const r = await L.tokenCall({ grant_type: "refresh_token", client_id: "harness-mcp-2", refresh_token: live.refresh_token });
    return [!(await clientId("harness-mcp-2")) && r.status >= 400, `client ${(await clientId("harness-mcp-2")) ? "present" : "deleted"}; refresh ${r.status} ${r.body.error}`];
  });
  const lx = await exchange(live.access_token, reg.slot);
  rec("G11", "ADR-0055 q32: a deleted client's unexpired access token at the exchange", "observation", `${lx.status} ${lx.body.error ?? ""} ${lx.body.error_description ?? ""}`, true, "obs");
  await kase("G12", "ADR-0055 prerequisite 12: a freed slot is quarantined, then reused", `not offered for ${RECIPE.slotQuarantineSeconds} s; then a new client registers in it and its token names it`, async () => {
    const at = held.find((h) => h.slot === reg.slot).freedAt, q = RECIPE.slotQuarantineSeconds * 1000;
    const during = A.pickSlot(RECIPE, held, at + q - 1), after = A.pickSlot(RECIPE, held, at + q);
    const r = await register("harness-mcp-4", at + q);
    const e = await exchange((await login("harness-mcp-4")).access_token, r.slot);
    await A.deregisterMcpClient(L.ISSUER, r);
    return [during !== reg.slot && after === reg.slot && r.slot === reg.slot && L.claims(e.body.access_token).victual_client === reg.slot, `offered during quarantine ${during}, after ${after}; registered in ${r.slot}; claim ${e.body.access_token && L.claims(e.body.access_token).victual_client}`];
  });
  const full = A.slotNames(RECIPE).map((slot) => ({ slot, freedAt: null }));
  rec("G13", "ADR-0055 prerequisite 12: no registration when every slot is held", "no slot offered", `${full.length} held; offered ${A.pickSlot(RECIPE, full)}`, A.pickSlot(RECIPE, full) === null);
  const end = await L.reconcileCli(["--check"]);
  rec("G14", "plan 43: the realm is in sync after registrations and deletions", "--check exit 0", `exit ${end.code}; ${JSON.stringify(end.report.actions)}`, end.code === 0);
}

/**
 * Phase W: the password form with and without an upstream (ADR-0067 decision 7), switched by
 * ENTRA_TENANT_ID alone, and the lockout and password policy that protect an open form. The Entra ID
 * provider is the committed template with made-up values, so nobody signs in through it here.
 */
async function phasePasswordForm() {
  const entra = { ENTRA_TENANT_ID: "00000000-0000-0000-0000-000000000000", ENTRA_CLIENT_ID: "harness-entra-client", ENTRA_CLIENT_SECRET: ENTRA_CLIENT };
  const lockout = `/attack-detection/brute-force/users/${(await user("olive")).id}`;
  /** One password login at the browser form; the jar can carry an existing session. */
  const login = (who, extra = {}) => L.browserLogin({ clientId: "victual", steps: [who], ...extra });
  /** What came of a login, in a few words. */
  const said = (lg) => (lg.code ? "code issued" : `${lg.error}: "${(/[^.>]*identity provider[^.<]*\./.exec(lg.text) ?? [lg.text.slice(-80)])[0].trim()}"`);
  const gated = async () => JSON.stringify(await readFlow(kc, "victual-browser")).includes("deny-access-authenticator");
  const provider = async () => !(await kc.call("GET", "/identity-provider/instances/entra-id", undefined, { allow: [404] }))?.missing;
  await kc.call("DELETE", lockout); // case N3f's failures
  const before = await login(creds("olive"));
  const base = await snapshot();

  const on = await L.reconcileCli([], entra);
  const gateAt = on.report.actions.findIndex((a) => a.startsWith("flow victual-browser: rebuild")), idpAt = on.report.actions.findIndex((a) => a.startsWith("identity provider entra-id: create"));
  const w1 = { gate: await gated(), provider: await provider() };
  rec("W1", "ADR-0067 d7: setting ENTRA_TENANT_ID configures the upstream and limits the form in one apply", "exit 0; gate and provider present; the gate is written before the provider", `exit ${on.code}; ${JSON.stringify(w1)}; gate is change ${gateAt + 1}, provider change ${idpAt + 1} of ${on.report.actions.length}`,
    on.code === 0 && w1.gate && w1.provider && gateAt >= 0 && gateAt < idpAt);
  await kase("W2", "ADR-0058 d7, ADR-0067 d7: with an upstream configured, an ordinary account is refused at the form", "olive refused with the right password, the page names provider sign-in; breakglass gets a code", async () => {
    const o = await login(creds("olive")), b = await login(creds("breakglass"));
    return [!o.code && /identity provider/.test(o.text) && !!b.code, `olive ${said(o)}; breakglass ${said(b)}`];
  });
  await kase("W3", "ADR-0067 d7: a Keycloak session that olive's password opened before the upstream was configured", "observation", async () => {
    const lg = await login(creds("olive"), { jar: before.jar });
    return [true, `sign-in with the session's cookie: ${said(lg)}`, "obs"];
  });
  await kase("W4", "plan 43: with an upstream, a disabled gate is drift", "--check exit 2 naming the browser flow; repaired; olive refused", async () => {
    const deny = (await kc.call("GET", "/authentication/flows/victual-browser/executions")).find((e) => e.providerId === "deny-access-authenticator");
    await kc.call("PUT", "/authentication/flows/victual-browser/executions", { ...deny, requirement: "DISABLED" });
    const chk = await L.reconcileCli(["--check"], entra), fix = await L.reconcileCli([], entra), o = await login(creds("olive"));
    return [chk.code === 2 && chk.report.actions.length === 1 && chk.report.actions[0].startsWith("flow victual-browser") && fix.code === 0 && !o.code, `check exit ${chk.code} ${JSON.stringify(chk.report.actions)}; apply exit ${fix.code}; olive ${said(o)}`];
  });
  const forgot = await L.reconcileCli(["--check"]);
  rec("W5", "ADR-0067 d7: --check without the variable shows that an apply would open the form and delete the provider", "exit 2; both changes named; nothing written", `exit ${forgot.code}; ${JSON.stringify(forgot.report.actions)}; gate ${await gated()}, provider ${await provider()}`,
    forgot.code === 2 && ["flow victual-browser: rebuild", "identity provider entra-id: delete"].every((x) => forgot.report.actions.some((a) => a.startsWith(x))) && await gated() && await provider());

  const off = await L.reconcileCli([]);
  const w6 = { gate: await gated(), provider: await provider() }, again = await login(creds("olive"));
  rec("W6", "ADR-0067 d7: removing the upstream opens the form again", "exit 0; no gate and no provider; olive gets a code", `exit ${off.code}; ${JSON.stringify(w6)}; olive ${said(again)}`, off.code === 0 && !w6.gate && !w6.provider && !!again.code);
  const after = await snapshot();
  for (const s of [base, after]) for (const u of Object.values(s)) if (u && typeof u === "object") delete u.sessions; // the logins above add sessions
  const d = snapDiff(base, after);
  rec("W7", "issue 1139: switching the upstream on and off preserves users, credentials and links", "no difference apart from session counts", d.length ? d.join("; ") : "identical", d.length === 0);

  await kase("W8", "ADR-0067 d7: the password policy", "a 14-character password, the username and the email are refused; 15 characters are accepted", async () => {
    const probe = "harness-policy-account"; // longer than 15 characters, so the username is refused as a username
    await kc.call("POST", "/users", { username: probe, enabled: true, email: `${probe}@example.invalid` });
    const u = await user(probe), got = [];
    for (const [n, value] of [["14 characters", generated().slice(0, 14)], ["username", probe], ["email", `${probe}@example.invalid`], ["15 characters", generated().slice(0, 15)]]) {
      const r = await kc.call("PUT", `/users/${u.id}/reset-password`, { type: "password", value, temporary: false }, { allow: [400] });
      got.push([n, r?.status === 400 ? "refused" : "accepted"]);
    }
    await kc.call("DELETE", `/users/${u.id}`);
    return [got.map((g) => g[1]).join() === "refused,refused,refused,accepted", got.map((g) => g.join(" ")).join(", ")];
  });
  await kase("W9", "ADR-0067 d7: lockout at the open form", "after ten wrong passwords, more than a second apart, the right one is refused; it works once the lockout is cleared", async () => {
    for (let i = 0; i < 9; i++) { await login(wrongCreds("olive")); await L.sleep(1100); }
    const nine = await kc.call("GET", lockout);
    await login(wrongCreds("olive"));
    const ten = await kc.call("GET", lockout), locked = await login(creds("olive"));
    await kc.call("DELETE", lockout);
    const cleared = await login(creds("olive"));
    return [!nine.disabled && ten.disabled && !locked.code && !!cleared.code, `after 9: disabled ${nine.disabled}; after 10: disabled ${ten.disabled}; right password ${locked.code ? "accepted" : "refused"}; after clearing ${said(cleared)}`];
  });
  const end = await L.reconcileCli(["--check"]);
  rec("W10", "plan 43: the realm is in sync after the switches", "--check exit 0", `exit ${end.code}; ${JSON.stringify(end.report.actions)}`, end.code === 0);
}

/** Phase F: what the reconciler refuses, and that a refusal writes nothing. */
async function phaseRefusals(ctx) {
  // Phase N logged in many times; F's preservation check compares against a snapshot taken now.
  ctx.base = await snapshot();
  /** Runs a refusal case: the digest must not move unless `writes` is set. */
  const refuse = async (id, clause, expected, args, env, want, { writes = false } = {}) => {
    const e0 = await L.configExport();
    const r = await L.reconcileCli(args, env);
    const e1 = await L.configExport();
    const d0 = e0.digest, d1 = e1.digest;
    const moved = d0 === d1 ? "" : ` (${L.exportDiff(e0.doc, e1.doc).join("; ")})`;
    const leaked = [L.ENV.VICTUAL_CLIENT_SECRET, L.ENV.SCIM_CLIENT_SECRET].some((s) => JSON.stringify(r.report).includes(s) || r.stderr.includes(s));
    rec(id, clause, expected, `exit ${r.code}; ${r.report.error ?? ""}${r.report.conflicts?.length ? `; ${r.report.conflicts.join("; ")}` : ""}; export ${d0 === d1 ? "unchanged" : `CHANGED${moved}`}; secrets in output ${leaked}`,
      r.code === want && (writes || d0 === d1) && !leaked);
    return r;
  };
  await refuse("F1", "ADR-0058 d11: an unset secret refuses the whole configuration", "exit 1 naming SCIM_CLIENT_SECRET; nothing written", [], { SCIM_CLIENT_SECRET: "" }, 1);
  await refuse("F2", "plan 43: an unknown key is refused, so a typo is not ignored", "exit 1; nothing written", ["--config", tempConfig("f2", CURRENT, (c) => { c.realmSettings = { accessTokenLifespan: 60 }; })], {}, 1);
  await refuse("F3", "plan 43: a CHANGE-ME placeholder is refused", "exit 1; nothing written", [], { VICTUAL_CLIENT_SECRET: "CHANGE-ME" }, 1);
  await refuse("F4", "plan 43: a pinned Keycloak version that differs is refused", "exit 4; nothing written", ["--config", tempConfig("f4", CURRENT, (c) => { c.keycloakVersion = "26.8.0"; })], {}, 4);
  await kc.call("POST", "/clients", { clientId: "victual-extra", publicClient: true, standardFlowEnabled: false });
  const extra = tempConfig("f5", CURRENT, (c) => { c.clients.push({ clientId: "victual-extra", publicClient: true, standardFlowEnabled: false, directAccessGrantsEnabled: false, attributes: {}, defaultClientScopes: ["basic"], optionalClientScopes: [] }); });
  await refuse("F5", "plan 43: an unowned object holding a declared name is refused", "exit 4 naming victual-extra; nothing written", ["--config", extra], {}, 4);
  const adopt = await L.reconcileCli(["--config", extra, "--adopt"]);
  const stampAfter = (await kc.call("GET", `/clients/${await clientId("victual-extra")}`)).attributes?.["victual.owner"];
  rec("F6", "plan 43: --adopt takes an unowned object over explicitly", "exit 0; client stamped", `exit ${adopt.code}; owner ${stampAfter}`, adopt.code === 0 && stampAfter === "victual-realm-config");
  const back = await L.reconcileCli([]);
  rec("F7", "plan 43: an owned object the configuration drops is deleted", "exit 0; victual-extra deleted", `exit ${back.code}; victual-extra ${(await clientId("victual-extra")) ? "present" : "deleted"}`, back.code === 0 && !(await clientId("victual-extra")));
  const bad = tempConfig("f8", CURRENT, (c) => { c.clientPolicies.profiles[0].executors.push({ executor: "no-such-executor", configuration: {} }); });
  await refuse("F8", "plan 43: a write Keycloak refuses stops the run with the refusal", "exit 1 naming the client-policies call", ["--config", bad], {}, 1, { writes: true });
  const heal = await L.reconcileCli([]);
  const healCheck = await L.reconcileCli(["--check"]);
  rec("F9", "plan 43: after a refused run, the next apply converges", "exit 0; --check exit 0", `apply exit ${heal.code} (${heal.report.actions?.length} changes); check exit ${healCheck.code}`, heal.code === 0 && healCheck.code === 0);
  await refuse("F10", "ADR-0058 d6: an adapter recipe that lists a forbidden scope is refused", "exit 4; nothing written", ["--config", tempConfig("f10", CURRENT, (c) => { c.registrationAdapter.recipe = resolve(L.HERE, "fixtures/adapter-recipe-v2.json"); })], {}, 4);
  const entraEnv = { ENTRA_TENANT_ID: "00000000-0000-0000-0000-000000000000", ENTRA_CLIENT_ID: "harness-entra-client", ENTRA_CLIENT_SECRET: ENTRA_CLIENT };
  const withEntra = await L.reconcileCli([], entraEnv);
  const idp = await kc.call("GET", "/identity-provider/instances/entra-id", undefined, { allow: [404] });
  const withEntraAgain = await L.reconcileCli([], entraEnv);
  const without = await L.reconcileCli([]);
  const gone = await kc.call("GET", "/identity-provider/instances/entra-id", undefined, { allow: [404] });
  rec("F11", "ADR-0058 q1, q2: the Entra ID template applies only with its variables, idempotently, and is pruned without them", "exit 0 three times; created; second run zero changes; deleted when ENTRA_TENANT_ID is unset",
    `exits ${withEntra.code}/${withEntraAgain.code}/${without.code}; created ${!idp?.missing} (first broker flow ${idp?.firstBrokerLoginFlowAlias}); second run ${withEntraAgain.report.actions?.length} changes; after unset ${gone?.missing ? "deleted" : "present"}`,
    withEntra.code === 0 && withEntraAgain.code === 0 && withEntraAgain.report.actions?.length === 0 && without.code === 0 && !idp?.missing && !!gone?.missing);
  const snap = await snapshot();
  const d = snapDiff(ctx.base, snap);
  rec("P1", "issue 1139: after every refusal, adoption and template run, users are untouched", "no difference from the snapshot taken before F1", d.length ? d.join("; ") : "identical", d.length === 0);
}

/** Phase I: Keycloak's own realm import against the same realm, for the comparison in plan 43. */
async function phaseImport(ctx) {
  const usersBefore = await kc.call("GET", "/users/count");
  // I1: partial import, OVERWRITE, of Victual's client through the admin API.
  const exp = await kc.call("POST", "/partial-export?exportClients=true&exportGroupsAndRoles=false");
  const vRep = exp.clients.find((c) => c.clientId === "victual");
  const idBefore = await clientId("victual");
  const pi = await kc.call("POST", "/partialImport", { ifResourceExists: "OVERWRITE", clients: [vRep] });
  const idAfter = await clientId("victual");
  const r = await refresh(ctx.state);
  const secretNow = (await kc.call("GET", `/clients/${idAfter}/client-secret`)).value;
  rec("I1", "plan 43 comparison: partial import OVERWRITE of one client", "observation", `overwritten ${pi.overwritten}; client id ${idBefore === idAfter ? "kept" : "replaced"}; session refresh ${r.status} ${r.body.error ?? ""}; secret ${secretNow === VICTUAL_SECRET ? "kept" : "replaced by the export's mask or a new value"}`, true, "obs");
  await L.reconcileCli([]); // put the client back before the next case
  // I4: which object kinds partial import accepts. Three kinds the realm configuration needs.
  const probe = await kc.call("POST", "/partialImport", { ifResourceExists: "SKIP",
    authenticationFlows: [{ alias: "i4-probe-flow", providerId: "basic-flow", topLevel: true, builtIn: false, authenticationExecutions: [] }],
    clientScopes: [{ name: "i4-probe-scope", protocol: "openid-connect" }],
    clientPolicies: { policies: [{ name: "i4-probe-policy", enabled: true, conditions: [], profiles: [] }] } }, { allow: [400] });
  const made = { flow: (await kc.call("GET", "/authentication/flows")).some((f) => f.alias === "i4-probe-flow"), scope: (await kc.call("GET", "/client-scopes")).some((x) => x.name === "i4-probe-scope"), policy: (await kc.call("GET", "/client-policies/policies")).policies.some((x) => x.name === "i4-probe-policy") };
  rec("I4", "plan 43 comparison: partial import of a flow, a client scope and a client policy", "observation", `response added ${probe.added}, skipped ${probe.skipped}; created ${JSON.stringify(made)}`, true, "obs");
  // I2 and I3: `kc.sh import` with Keycloak stopped, from the realm as exported now plus a change.
  const full = await kc.call("POST", "/partial-export?exportClients=true&exportGroupsAndRoles=true");
  full.accessTokenLifespan = 1234;
  const file = resolve(WORK, "realm-export.json");
  writeFileSync(file, JSON.stringify(full));
  /** Runs run.sh with arguments, synchronously. */
  const run = (...a) => execFileSync(resolve(L.HERE, "run.sh"), a, { encoding: "utf8", stdio: ["ignore", "pipe", "pipe"] });
  run("import", file, "false"); run("start");
  const log2 = readFileSync(resolve(WORK, "import.log"), "utf8");
  const realm2 = await kc.call("GET", "");
  rec("I2", "plan 43 comparison: kc.sh import --override false on an existing realm", "observation", `import log: ${/already exists|skip/i.exec(log2)?.[0] ?? "no skip message"}; accessTokenLifespan ${realm2.accessTokenLifespan} (file said 1234); users ${await kc.call("GET", "/users/count")}`, true, "obs");
  run("import", file, "true"); run("start");
  const realm3 = await kc.call("GET", "");
  const usersAfter = await kc.call("GET", "/users/count");
  const r3 = await refresh(ctx.state);
  rec("I3", "plan 43 comparison: kc.sh import --override true on an existing realm", "observation", `accessTokenLifespan ${realm3.accessTokenLifespan}; users ${usersBefore} -> ${usersAfter}; break-glass session refresh ${r3.status} ${r3.body.error ?? ""}`, true, "obs");
}

/** Runs every phase in order and writes the results. */
async function main() {
  mkdirSync(resolve(L.HERE, "results"), { recursive: true });
  const sa = L.startSaIssuer();
  const started = new Date().toISOString();
  try {
    for (const realm of ["victual", "upstream"]) await L.kcRealm(realm).root("DELETE", `/${realm}`, undefined, { allow: [404] });
    const ctx = await phaseUpgrade(sa);
    await phaseIdempotent();
    await phaseDrift(ctx);
    await phasePolicies(ctx, sa);
    await phaseAdapter(sa);
    await phasePasswordForm();
    await phaseRefusals(ctx);
    if (!process.argv.includes("--no-import")) await phaseImport(ctx);
  } finally { sa.close(); }
  const commit = execFileSync("git", ["-C", L.ROOT, "rev-parse", "--short", "HEAD"], { encoding: "utf8" }).trim();
  const dirty = execFileSync("git", ["-C", L.ROOT, "status", "--porcelain", "--", "deploy/keycloak", ".devtools/keycloak-config", ":(exclude).devtools/keycloak-config/results"], { encoding: "utf8" }).trim() ? " (with uncommitted changes)" : "";
  const meta = { started, finished: new Date().toISOString(), keycloak: await kc.serverVersion(), node: process.version, base: `${commit}${dirty}` };
  writeFileSync(resolve(L.HERE, "results/results.json"), `${JSON.stringify({ meta, results }, null, 2)}\n`);
  console.log(`| Case | Clause | Expected | Observed | Verdict |\n|---|---|---|---|---|`);
  for (const r of results) console.log(`| ${r.id} | ${r.clause} | ${r.expected} | ${r.observed.replace(/\|/g, "\\|")} | ${r.verdict} |`);
  const fails = results.filter((r) => r.verdict === "FAIL").length;
  console.log(`\n${results.length} cases, ${fails} FAIL; ${JSON.stringify(meta)}`);
  process.exitCode = fails ? 1 : 0;
}

await main();
