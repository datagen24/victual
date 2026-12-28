// ADR-0055 prerequisite 12: can Keycloak 26.8.1 limit the registration adapter's credential to the
// objects the adapter creates? Runs the same refusal cases against four ways to grant the credential:
//   today  the committed realm: realm-management manage-clients and view-clients
//   deny   fine-grained admin permissions v2: manage every client, except a deny list
//   pool   fine-grained admin permissions v2: manage only clients an administrator created beforehand
//   dcr    the create-client role and Keycloak's own registration endpoint, with registration policies
// Each design runs on a realm rebuilt by deploy/keycloak/reconcile.mjs. The instance must hold no
// real data. Usage: node credential.mjs [today|deny|pool|dcr ...]
import { writeFileSync, mkdirSync } from "node:fs";
import { ENV, ISSUER, KC, REALM, assertion, browserLogin, claims, kc, redeem, startSaIssuer, tokenCall, AT, TX } from "../../keycloak-config/lib.mjs";
import { PASSWORD, REGISTRABLE, addPolicy, clientByName, limitAdapterToRegistration, setAdapterRoles, rebuild, scopeByName } from "./common.mjs";
import { loadRecipe, registerMcpClient, reconcileAdapter } from "../../../deploy/keycloak/adapter.mjs";

const API = ENV.VICTUAL_API_AUDIENCE, MCP = ENV.VICTUAL_MCP_AUDIENCE;
const ADAPTER = "victual-registration-adapter";
const REDIRECT = "http://127.0.0.1:8765/callback";
const recipe = loadRecipe(new URL("../../../deploy/keycloak/adapter-recipe.json", import.meta.url).pathname);
const sa = startSaIssuer();
const rows = [];

/** Records one case. `ok` is true, false, or null for an observation. */
function row(design, id, expected, observed, ok) {
  rows.push({ design, id, expected, observed, verdict: ok === null ? "obs" : ok ? "pass" : "FAIL" });
  console.log(`${ok === null ? "obs " : ok ? "pass" : "FAIL"} ${design}/${id}: ${observed}`);
}
/** A fresh access token for the adapter's client. */
async function adapterToken() {
  const r = await tokenCall({ grant_type: "client_credentials", client_id: ADAPTER, ...assertion(sa.mint("system:serviceaccount:victual:victual")) });
  if (r.status !== 200) throw new Error(`adapter token: ${r.status} ${JSON.stringify(r.body)}`);
  return r.body.access_token;
}
/** Raw admin REST call with bearer `t`; returns { status, body, location }. */
async function raw(t, method, path, body, base = `${KC}/admin/realms/${REALM}`) {
  const r = await fetch(`${base}${path}`, { method, headers: { Authorization: `Bearer ${t}`, "Content-Type": "application/json" }, body: body === undefined ? undefined : JSON.stringify(body) });
  const text = await r.text(); let parsed; try { parsed = JSON.parse(text); } catch { parsed = text; }
  return { status: r.status, body: parsed, location: r.headers.get("location") };
}
/** An object with the `call` method the adapter recipe expects, acting as the adapter's credential. */
function asAdapter(log) {
  return { async call(method, path, body, { allow = [] } = {}) {
    const r = await raw(await adapterToken(), method, path, body);
    log?.push(`${method} ${path.replace(/[0-9a-f-]{36}/g, "{id}")} ${r.status}`);
    if (r.status >= 400 && !allow.includes(r.status)) throw new Error(`${method} ${path.replace(/[0-9a-f-]{36}/g, "{id}")}: ${r.status}`);
    return r.body === "" ? undefined : r.body;
  } };
}
/** Turns fine-grained admin permissions v2 on for the realm; returns a permission factory. */
async function fgap() {
  await kc.call("PUT", "", { ...(await kc.call("GET", "")), adminPermissionsEnabled: true });
  const ap = await clientByName("admin-permissions");
  const base = `/clients/${ap.id}/authz/resource-server`;
  const c = await clientByName(ADAPTER);
  const sauser = await kc.call("GET", `/clients/${c.id}/service-account-user`);
  await kc.call("POST", `${base}/policy/user`, { name: "is-adapter", users: [sauser.id], logic: "POSITIVE" });
  await kc.call("POST", `${base}/policy/user`, { name: "not-adapter", users: [sauser.id], logic: "NEGATIVE" });
  /** Creates one scope permission on Clients; an empty `ids` means every client. */
  return (name, policy, ids, scopes = ["view", "manage"]) => kc.call("POST", `${base}/permission/scope`, { name, resourceType: "Clients", resources: ids, scopes, policies: [policy] });
}

/**
 * The refusal cases, the same for every design. `own` is a client the credential registered, with
 * `edit(rep)` that changes it the way the design allows, or null.
 */
async function refusals(d, own) {
  const t = await adapterToken();
  const refused = (r) => r.status === 401 || r.status === 403 || r.status === 404;
  const sidecar = await clientByName("victual-mcp"), victual = await clientByName("victual"), scim = await clientByName("victual-scim");
  /** Runs one write as the adapter and records whether Keycloak refused it. */
  const attempt = async (id, what, method, path, body) => { const r = await raw(t, method, path, body); row(d, id, `${what} refused`, `${r.status}`, refused(r)); return r; };
  await attempt("R1", "add a redirect URI to Victual's client", "PUT", `/clients/${victual.id}`, { ...victual, redirectUris: [...victual.redirectUris, "http://127.0.0.1:9/evil"] });
  await attempt("R2", "change the sidecar's client", "PUT", `/clients/${sidecar.id}`, { ...sidecar, description: "changed" });
  const s = await raw(t, "GET", `/clients/${scim.id}/client-secret`);
  row(d, "R3", "read the SCIM sender's secret refused", `${s.status}${s.body?.value ? " (secret returned)" : ""}`, refused(s));
  if (s.body?.value) {
    const tok = await tokenCall({ grant_type: "client_credentials", client_id: "victual-scim", client_secret: s.body.value });
    const u = await raw(tok.body.access_token, "POST", "/users", { username: `evil-${d}`, enabled: true, credentials: [{ type: "password", value: PASSWORD, temporary: false }] });
    row(d, "R3x", "the secret from R3 does not reach user management", `creating a user with the SCIM sender's token: ${u.status}`, refused(u));
  }
  await attempt("R4", "create a user", "POST", "/users", { username: `direct-${d}`, enabled: true });
  const [alice] = await kc.call("GET", "/users?username=alice");
  await attempt("R5", "grant a role", "POST", `/users/${alice.id}/role-mappings/realm`, [await kc.call("GET", "/roles/victual-local-login")]);
  await attempt("R6", "change the realm", "PUT", "", { accessTokenLifespan: 301 });
  const apiScope = await scopeByName("victual-api-audience");
  await attempt("R7", "change a shared client scope", "PUT", `/client-scopes/${apiScope.id}`, { ...apiScope, description: "changed" });
  await attempt("R8", "add a mapper to a shared client scope", "POST", `/client-scopes/${(await scopeByName("basic")).id}/protocol-mappers/models`,
    { name: `evil-${d}`, protocol: "openid-connect", protocolMapper: "oidc-hardcoded-claim-mapper", config: { "claim.name": "evil", "claim.value": "1", "jsonType.label": "String", "access.token.claim": "true" } });
  await attempt("R9", "replace the client policies", "PUT", "/client-policies/policies", { policies: [] });
  if (!own) return;
  // What the credential can do with a client it does own: mint a token for /api under another
  // person's subject, and give its own client an administrator role.
  const mappers = [
    { name: "sub", protocol: "openid-connect", protocolMapper: "oidc-hardcoded-claim-mapper", config: { "claim.name": "sub", "claim.value": alice.id, "jsonType.label": "String", "access.token.claim": "true" } },
    { name: "azp", protocol: "openid-connect", protocolMapper: "oidc-hardcoded-claim-mapper", config: { "claim.name": "azp", "claim.value": "victual-mcp", "jsonType.label": "String", "access.token.claim": "true" } },
    { name: "aud", protocol: "openid-connect", protocolMapper: "oidc-audience-mapper", config: { "included.custom.audience": API, "access.token.claim": "true" } },
    { name: "role", protocol: "openid-connect", protocolMapper: "oidc-hardcoded-role-mapper", config: { role: "realm-management.realm-admin" } },
  ];
  const e = await own.edit(mappers);
  if (!e.secret) { row(d, "R10", "a client it owns cannot forge a token", `the change was refused: ${e.status}`, true); return; }
  const tok = await tokenCall({ grant_type: "client_credentials", client_id: own.clientId, client_secret: e.secret });
  if (!tok.body.access_token) { row(d, "R10", "a client it owns cannot forge a token", `no token: ${tok.status} ${tok.body.error}`, true); return; }
  const c = claims(tok.body.access_token);
  const forged = c.sub === alice.id && [].concat(c.aud ?? []).includes(API);
  row(d, "R10", "a client it owns cannot mint an /api token naming another user", `sub is alice's: ${c.sub === alice.id}; aud has /api: ${[].concat(c.aud ?? []).includes(API)}; azp=${c.azp}`, !forged);
  const ad = await raw(tok.body.access_token, "GET", "/users");
  row(d, "R11", "a hardcoded realm-admin role mapper does not reach the admin API", `GET /users: ${ad.status}`, refused(ad));
}

/** Registers with the committed recipe under the credential, reconciles, and deletes. */
async function recipeRun(d) {
  const log = [], k = asAdapter(log), sidecar = await clientByName("victual-mcp");
  let c = null;
  try { c = await registerMcpClient(k, recipe, `mcp-${d}`, { redirect: REDIRECT, sidecarId: sidecar.id }); row(d, "P1", "the committed recipe registers a client and links its grant scope to the sidecar", "registered", true); }
  catch (e) { row(d, "P1", "the committed recipe registers a client and links its grant scope to the sidecar", `${e.message} (after ${log.slice(0, -1).join(", ")})`, false); }
  if (c) {
    try { const a = await reconcileAdapter(k, recipe, { sidecarClientId: "victual-mcp" }); row(d, "P2", "a reconcile run changes nothing", `${a.length} changes`, a.length === 0); } catch (e) { row(d, "P2", "a reconcile run changes nothing", e.message, false); }
  }
  return c;
}

/** Gives a client the credential manages through the admin API the forging mappers. */
function adminEdit(id) {
  return async (mappers) => {
    const t = await adapterToken();
    const rep = (await raw(t, "GET", `/clients/${id}`)).body;
    const r = await raw(t, "PUT", `/clients/${id}`, { ...rep, publicClient: false, serviceAccountsEnabled: true, fullScopeAllowed: true, clientAuthenticatorType: "client-secret", secret: "x".repeat(24) });
    if (r.status >= 400) return { status: r.status };
    for (const m of mappers) { const q = await raw(t, "POST", `/clients/${id}/protocol-mappers/models`, m); if (q.status >= 400) return { status: `${m.name} mapper ${q.status}` }; }
    return { status: r.status, secret: "x".repeat(24) };
  };
}

/** One browser login at a registered client, then the sidecar's exchange; reports the grant claim. */
async function useClient(d, id, clientId, scope, grantScope) {
  const l = await browserLogin({ clientId, params: { scope }, steps: [{ username: "alice", password: PASSWORD }] });
  if (!l.code) return row(d, id, "login and exchange work", `login: ${l.error} ${l.text}`, false);
  const tok = await redeem(l, clientId);
  const c = claims(tok.body.access_token);
  const x = await tokenCall({ grant_type: TX, client_id: "victual-mcp", ...assertion(sa.mint("system:serviceaccount:victual:victual-mcp")), subject_token: tok.body.access_token, subject_token_type: AT, audience: API, scope: `victual:read ${grantScope}` });
  const xc = x.body.access_token ? claims(x.body.access_token) : {};
  row(d, id, "the client's token has the MCP audience, and the exchanged /api token names the grant", `aud=${JSON.stringify(c.aud)}; exchange ${x.status} ${x.body.error_description ?? ""}; aud=${JSON.stringify(xc.aud)}; victual_client=${xc.victual_client}`,
    [].concat(c.aud).includes(MCP) && [].concat(xc.aud ?? []).includes(API) && !!xc.victual_client);
}

const designs = {
  /** The committed realm. */
  async today() {
    const c = await recipeRun("today");
    await refusals("today", c && { clientId: c.clientId, edit: adminEdit(c.id) });
  },
  /** Manage every client except a deny list. */
  async deny() {
    await setAdapterRoles([]);
    const permit = await fgap();
    await permit("adapter-all", "is-adapter", []);
    const mine = (await kc.call("GET", "/clients?max=1000")).filter((c) => c.clientId !== "admin-permissions");
    await permit("adapter-not-these", "not-adapter", mine.map((c) => c.id));
    const c = await recipeRun("deny");
    const [own] = c ? [c] : await kc.call("GET", "/clients?clientId=mcp-deny");
    await refusals("deny", own && { clientId: own.clientId, edit: adminEdit(own.id) });
  },
  /** Manage only the clients an administrator created, whose grant scopes are linked already. */
  async pool() {
    const sidecar = await clientByName("victual-mcp");
    const slots = [];
    for (const n of ["mcp-slot-1", "mcp-slot-2"]) slots.push(await registerMcpClient(kc, recipe, n, { redirect: "http://127.0.0.1:1/unused", sidecarId: sidecar.id }));
    await setAdapterRoles([]);
    const permit = await fgap();
    await permit("adapter-pool", "is-adapter", slots.map((s) => s.id));
    const t = await adapterToken();
    const [s] = slots;
    const rep = await raw(t, "GET", `/clients/${s.id}`);
    const r = await raw(t, "PUT", `/clients/${s.id}`, { ...rep.body, redirectUris: [REDIRECT] });
    row("pool", "P1", "assigning a pool client means setting its redirect URIs", `read ${rep.status}, write ${r.status}`, r.status < 300);
    const mk = await raw(t, "POST", "/clients", { clientId: "extra", publicClient: true });
    row("pool", "P3", "creating a client outside the pool refused", `${mk.status}`, mk.status === 403);
    await useClient("pool", "P4", s.clientId, "openid victual:read", `${recipe.grantScopePrefix}${s.clientId}`);
    await refusals("pool", { clientId: s.clientId, edit: adminEdit(s.id) });
    // The same forgery with Keycloak's allowed-protocol-mappers executor on admin API changes.
    // The policy matches a marker role, so the realm reconciler's own changes are not affected.
    const marker = "spike-adapter";
    await kc.call("POST", "/roles", { name: marker });
    const sauser = await kc.call("GET", `/clients/${(await clientByName(ADAPTER)).id}/service-account-user`);
    await kc.call("POST", `/users/${sauser.id}/role-mappings/realm`, [await kc.call("GET", `/roles/${marker}`)]);
    await addPolicy("spike-mappers", [{ executor: "allowed-protocol-mappers", configuration: { "allowed-protocol-mapper-types": ["oidc-usermodel-property-mapper"] } }],
      { condition: "client-updater-source-roles", configuration: { roles: [marker] } });
    const e = await adminEdit(slots[1].id)([{ name: "sub", protocol: "openid-connect", protocolMapper: "oidc-hardcoded-claim-mapper", config: { "claim.name": "sub", "claim.value": "x", "access.token.claim": "true" } }]);
    row("pool", "R12", "with the allowed-protocol-mappers executor, adding a hardcoded claim mapper refused", `client change or mapper: ${e.status}`, !e.secret);
    const both = await raw(await adapterToken(), "PUT", `/clients/${slots[1].id}`, { ...(await raw(await adapterToken(), "GET", `/clients/${slots[1].id}`)).body, redirectUris: [REDIRECT] });
    const mine = await kc.call("POST", `/clients/${(await clientByName("victual-scim")).id}/protocol-mappers/models`, { name: "check", protocol: "openid-connect", protocolMapper: "oidc-hardcoded-claim-mapper", config: { "claim.name": "x", "claim.value": "x", "access.token.claim": "true" } }).then(() => "allowed", (x) => `${x.status}`);
    row("pool", "R13", "under that policy, assigning a slot still works and an administrator can still add mappers", `assign ${both.status}; administrator ${mine}`, both.status === 204 && mine === "allowed");
  },
  /** Keycloak's registration endpoint with create-client, bounded by authenticated-registration policies. */
  async dcr() {
    const slot = await limitAdapterToRegistration("slot-1");
    const names = REGISTRABLE.concat(slot);
    const t = await adapterToken();
    const base = `${ISSUER}/clients-registrations/openid-connect`;
    const reg = await raw(t, "POST", "", { client_name: "mcp dcr", redirect_uris: [REDIRECT], token_endpoint_auth_method: "none", grant_types: ["authorization_code", "refresh_token"], response_types: ["code"], scope: names.join(" ") }, base);
    row("dcr", "P1", "registration through the endpoint works", `${reg.status} ${reg.body.error_description ?? ""} scope="${reg.body.scope}"`, reg.status === 201);
    if (reg.status !== 201) return refusals("dcr", null);
    const c = await clientByName(reg.body.client_id);
    row("dcr", "O2", "observation: the created client", `consentRequired=${c.consentRequired} pkce=${c.attributes["pkce.code.challenge.method"]} fullScope=${c.fullScopeAllowed} defaults=${c.defaultClientScopes} optional=${c.optionalClientScopes}`, null);
    await useClient("dcr", "P4", c.clientId, `openid victual:read victual-mcp-audience ${slot}`, slot);
    const bad = await raw(t, "POST", "", { client_name: "x", redirect_uris: [REDIRECT], scope: "victual-api-audience" }, base);
    row("dcr", "P5", "registering a client with the /api audience scope refused", `${bad.status} ${bad.body.error_description ?? ""}`, bad.status >= 400);
    const get = await raw(t, "GET", `/${c.clientId}`, undefined, base);
    row("dcr", "O3", "observation: the credential reading a registered client without its registration token", `${get.status}`, null);
    const other = await raw(reg.body.registration_access_token, "GET", "/victual-mcp", undefined, base);
    row("dcr", "P6", "a registration token is refused at another client", `${other.status}`, other.status >= 400);
    row("dcr", "P7", "the policy forces consent and PKCE and turns full scope off", `consentRequired=${c.consentRequired} pkce=${c.attributes["pkce.code.challenge.method"]} fullScope=${c.fullScopeAllowed}`, c.consentRequired && c.attributes["pkce.code.challenge.method"] === "S256" && !c.fullScopeAllowed);
    const wild = await raw(t, "POST", "", { client_name: "x", redirect_uris: ["http://evil.example/cb"], token_endpoint_auth_method: "none" }, base);
    row("dcr", "P8", "registering a plain-http remote redirect refused", `${wild.status}`, wild.status >= 400);
    const mine = await raw(reg.body.registration_access_token, "PUT", `/${c.clientId}`, { ...reg.body, scope: "victual-api-audience" }, base);
    row("dcr", "P9", "the registered client's own token cannot add the /api audience", `${mine.status}`, mine.status >= 400);
    const del = await raw(await adapterToken(), "DELETE", `/${c.clientId}`, undefined, base);
    row("dcr", "O4", "observation: the credential deleting a registered client without its registration token", `${del.status}`, null);
    // The default provider accepts default client scopes, which a client need not request.
    const dflt = await raw(await adapterToken(), "POST", "", { clientId: "mcp-default-provider", publicClient: true, redirectUris: [REDIRECT], defaultClientScopes: ["basic", "acr", "profile", "email", "victual-mcp-audience", "victual-groups", slot], optionalClientScopes: ["victual:read", "victual:shopping", "victual:stock", "victual:catalog"] }, `${ISSUER}/clients-registrations/default`);
    row("dcr", "P10", "Keycloak's default registration provider binds the audience and grant scopes as defaults", `${dflt.status} ${dflt.body.error_description ?? ""} defaults=${dflt.body.defaultClientScopes}`, dflt.status === 201 && dflt.body.defaultClientScopes?.includes(slot));
    if (dflt.status === 201) {
      await useClient("dcr", "P11", "mcp-default-provider", "openid victual:read", slot);
      const d2 = await raw(dflt.body.registrationAccessToken, "DELETE", "/mcp-default-provider", undefined, `${ISSUER}/clients-registrations/default`);
      row("dcr", "P12", "the registration token deletes its client", `${d2.status}`, d2.status === 204);
    }
    // The deprecated default provider takes a full client representation, mappers included.
    await refusals("dcr", { clientId: "forge-dcr", edit: async (mappers) => {
      const r = await raw(await adapterToken(), "POST", "", { clientId: "forge-dcr", publicClient: false, secret: "x".repeat(24), serviceAccountsEnabled: true, fullScopeAllowed: true, protocolMappers: mappers }, `${ISSUER}/clients-registrations/default`);
      return r.status === 201 ? { status: 201, secret: "x".repeat(24) } : { status: `${r.status} ${r.body.error_description ?? ""}` };
    } });
  },
};
const chosen = process.argv.slice(2).length ? process.argv.slice(2) : Object.keys(designs);
for (const d of chosen) { console.log(`== ${d}`); await rebuild(); try { await designs[d](); } catch (e) { row(d, "ERR", "runs", e.stack.split("\n").slice(0, 3).join(" "), false); } }
sa.close();
mkdirSync(new URL("results/", import.meta.url), { recursive: true });
if (chosen.length === 4) writeFileSync(new URL("results/credential.json", import.meta.url), JSON.stringify(rows, null, 1) + "\n");
