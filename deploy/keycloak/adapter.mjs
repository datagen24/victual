// Victual's registration adapter for Keycloak (ADR-0055 decision 8), as a pinned recipe.
//
// The adapter's credential holds only Keycloak's create-client role (ADR-0055 question 32). It
// registers one public MCP client per dynamic registration through Keycloak's own registration
// endpoint, where the realm's registration and client policies limit what it may ask for. It cannot
// create client scopes, so the realm reconciler creates a fixed pool of grant scopes beforehand, the
// slots, and links them to the sidecar. A registered client holds one slot, whose hardcoded mapper
// names the slot in exchanged tokens (prerequisite 10); Victual maps the slot to the registration.
//
// Two halves live here. registerMcpClient(), deregisterMcpClient() and pickSlot() are the reference
// implementation of what Victual's own adapter does, with the adapter's credential. reconcileAdapter()
// runs with the realm administrator's credential: it keeps the slots, and brings registered clients to
// the recipe's current version (question 18). Every object carries `victual.owner =
// victual-registration-adapter` and `victual.recipe = <version>`. Registrations are not in Git; the
// recipe is.
import { readFileSync } from "node:fs";

export const OWNER = "victual-registration-adapter";
export const OWNER_ATTR = "victual.owner";
export const RECIPE_ATTR = "victual.recipe";
export const SLOT_ATTR = "victual.grant-slot";

/** Raised when the recipe cannot be applied without breaking the realm or a registration. */
export class RecipeError extends Error {}

/** Loads the recipe file and checks that the version it builds exists. */
export function loadRecipe(file) {
  const r = JSON.parse(readFileSync(file, "utf8"));
  if (!r.versions?.[String(r.version)]) throw new Error(`${file}: recipe version ${r.version} is not defined`);
  return r;
}

/** True when an object's attributes say the adapter owns it. */
export const isAdapterOwned = (o) => o?.attributes?.[OWNER_ATTR] === OWNER;

/** The ownership stamp for the recipe's version. */
const stamp = (recipe) => ({ [OWNER_ATTR]: OWNER, [RECIPE_ATTR]: String(recipe.version) });

/** Maps client-scope names to ids. */
const scopeIds = async (kc) => Object.fromEntries((await kc.call("GET", "/client-scopes")).map((s) => [s.name, s.id]));

/** The names of the recipe's slots, `slot-01` upwards. Recipes before version 4 have none. */
export const slotNames = (recipe) => Array.from({ length: recipe.slots ?? 0 }, (_, i) => `slot-${String(i + 1).padStart(2, "0")}`);

/** The client scope that holds `slot`. */
export const slotScope = (recipe, slot) => `${recipe.grantScopePrefix}${slot}`;

/** Every client scope a registered client may hold: the realm's registration policy allows only these. */
export function registrableScopes(recipe) {
  const v = recipe.versions[recipe.version];
  return [...v.defaultScopes, ...v.optionalScopes, ...slotNames(recipe).map((n) => slotScope(recipe, n))];
}

/**
 * The first slot a new registration may take, or null when the pool is exhausted. `held` lists
 * Victual's registrations as { slot, freedAt }, where freedAt is null while the client exists and the
 * time of its deletion in milliseconds afterwards. A freed slot stays unused for the recipe's
 * quarantine, because a token issued to the old client still names it.
 */
export function pickSlot(recipe, held, now = Date.now()) {
  const busy = new Set(held.filter((h) => h.freedAt === null || h.freedAt + recipe.slotQuarantineSeconds * 1000 > now).map((h) => h.slot));
  return slotNames(recipe).find((n) => !busy.has(n)) ?? null;
}

/** The grant scope's hardcoded-claim mapper for `slot`. */
function grantMapper(recipe, slot) {
  return {
    name: "victual-grant-client", protocol: "openid-connect", protocolMapper: "oidc-hardcoded-claim-mapper",
    config: { "claim.name": recipe.grantClaim, "claim.value": slot, "jsonType.label": "String",
      "access.token.claim": "true", "id.token.claim": "false", "introspection.token.claim": "true",
      ...recipe.versions[recipe.version].mapperExtra },
  };
}

/** The grant scope for `slot`, without its mapper. */
function grantScopeRep(recipe, slot) {
  return {
    name: slotScope(recipe, slot), protocol: "openid-connect",
    attributes: { "include.in.token.scope": "true", "display.on.consent.screen": "false", ...stamp(recipe), [SLOT_ATTR]: slot },
  };
}

/** The client fields the recipe fixes; redirect URIs are per registration and not included. */
function clientFields(recipe, slot) {
  return {
    enabled: true, protocol: "openid-connect", publicClient: true, description: recipe.versions[recipe.version].description,
    standardFlowEnabled: true, directAccessGrantsEnabled: false, implicitFlowEnabled: false, serviceAccountsEnabled: false,
    fullScopeAllowed: false, consentRequired: true,
    attributes: { "pkce.code.challenge.method": "S256", ...stamp(recipe), [SLOT_ATTR]: slot },
  };
}

/** The default and optional client-scope names of an MCP client that holds `slot`. */
function scopeLists(recipe, slot) {
  const v = recipe.versions[recipe.version];
  return { defaults: [...v.defaultScopes, slotScope(recipe, slot)], optional: [...v.optionalScopes] };
}

/** Error raised when Keycloak's registration endpoint refuses a request; carries the status. */
export class RegistrationError extends Error {
  /** Builds the error from the response status and text. */
  constructor(method, status, text) { super(`${method} client registration -> ${status} ${String(text).slice(0, 300)}`); this.status = status; }
}

/** Sends one request to Keycloak's default registration provider with bearer `token`. */
async function registration(issuer, token, method, path, body) {
  const r = await fetch(`${issuer}/clients-registrations/default${path}`, { method, headers: { Authorization: `Bearer ${token}`, "Content-Type": "application/json" }, body: body === undefined ? undefined : JSON.stringify(body) });
  const text = await r.text();
  if (!r.ok) throw new RegistrationError(method, r.status, text);
  return text ? JSON.parse(text) : null;
}

/**
 * Registers one MCP client with the adapter's access token. Returns { clientId, id, slot,
 * registrationToken }. Victual stores all four: the adapter's credential cannot read or delete the
 * client afterwards, only the registration token can.
 */
export async function registerMcpClient(issuer, token, recipe, { clientId, redirectUris, slot }) {
  const lists = scopeLists(recipe, slot);
  const c = await registration(issuer, token, "POST", "", { clientId, ...clientFields(recipe, slot), redirectUris, defaultClientScopes: lists.defaults, optionalClientScopes: lists.optional });
  return { clientId: c.clientId, id: c.id, slot, registrationToken: c.registrationAccessToken };
}

/** Deletes a registered client with its stored registration token. */
export const deregisterMcpClient = (issuer, reg) => registration(issuer, reg.registrationToken, "DELETE", `/${encodeURIComponent(reg.clientId)}`);

/** Brings one slot's scope, mapper and sidecar link to the recipe. `have` is the scope or undefined. */
async function syncSlot(kc, act, recipe, slot, have, sidecar, linked) {
  const want = grantScopeRep(recipe, slot), mapper = grantMapper(recipe, slot);
  if (!have) {
    await act(`adapter scope ${want.name}: create`, async () => { await kc.call("POST", "/client-scopes", { ...want, protocolMappers: [mapper] }); });
  } else {
    const d = Object.keys(want.attributes).filter((k) => have.attributes?.[k] !== want.attributes[k]);
    if (d.length) await act(`adapter scope ${want.name}: set ${d.join(",")}`, () => kc.call("PUT", `/client-scopes/${have.id}`, { ...have, attributes: { ...have.attributes, ...want.attributes } }));
    const base = `/client-scopes/${have.id}/protocol-mappers/models`;
    const mappers = have.protocolMappers ?? [];
    const keep = mappers.find((m) => m.name === mapper.name && m.protocolMapper === mapper.protocolMapper);
    for (const m of mappers.filter((x) => x !== keep)) await act(`adapter scope ${want.name}: remove mapper ${m.name}`, () => kc.call("DELETE", `${base}/${m.id}`));
    if (!keep) await act(`adapter scope ${want.name}: create mapper`, () => kc.call("POST", base, mapper));
    else {
      const changed = Object.keys(mapper.config).filter((k) => keep.config[k] !== mapper.config[k]);
      if (changed.length) await act(`adapter scope ${want.name}: mapper ${changed.join(",")}`, () => kc.call("PUT", `${base}/${keep.id}`, { ...keep, config: { ...keep.config, ...mapper.config } }));
    }
  }
  if (sidecar && !linked.includes(want.name)) await act(`sidecar: add optional scope ${want.name}`, async () => kc.call("PUT", `/clients/${sidecar.id}/optional-client-scopes/${have?.id ?? (await scopeIds(kc))[want.name]}`));
}

/**
 * Creates and repairs the slots, brings every adapter-owned client to the recipe's current version,
 * and deletes owned grant scopes that are not slots. With `check` set it only reports. Returns the list
 * of changes. A client registered before version 4 held a grant scope of its own; it takes a free slot.
 * Throws RecipeError when the recipe lists a scope in `forbidden`, because the realm reconciler would
 * remove it again on every run, and when it drops a slot that a client holds.
 */
export async function reconcileAdapter(kc, recipe, { sidecarClientId, check = false, forbidden = [] } = {}) {
  const clash = registrableScopes(recipe).filter((n) => forbidden.includes(n));
  if (clash.length) throw new RecipeError(`adapter recipe ${recipe.version} lists forbidden client scopes: ${clash.join(", ")}`);
  const actions = [];
  /** Records a change and performs it unless in check mode. */
  const act = async (msg, fn) => { actions.push(msg); if (!check) await fn(); };
  const slots = slotNames(recipe);
  const all = await kc.call("GET", "/clients?max=10000");
  const clients = all.filter(isAdapterOwned);
  const held = clients.map((c) => c.attributes[SLOT_ATTR]).filter(Boolean);
  const duplicate = held.find((slot, i) => held.indexOf(slot) !== i);
  if (duplicate) {
    const owners = clients.filter((c) => c.attributes[SLOT_ATTR] === duplicate).map((c) => c.clientId);
    throw new RecipeError('Multiple registered clients hold ' + duplicate + ': ' + owners.join(', '));
  }
  const dropped = held.filter((n) => !slots.includes(n));
  if (dropped.length) throw new RecipeError(`adapter recipe ${recipe.version} has ${slots.length} slots, but registered clients hold ${dropped.join(", ")}`);
  const scopes = (await kc.call("GET", "/client-scopes")).filter(isAdapterOwned);
  const sidecar = all.find((c) => c.clientId === sidecarClientId);
  const linked = sidecar ? (await kc.call("GET", `/clients/${sidecar.id}/optional-client-scopes`)).map((s) => s.name) : [];
  for (const n of slots) await syncSlot(kc, act, recipe, n, scopes.find((s) => s.name === slotScope(recipe, n)), sidecar, linked);
  const ids = await scopeIds(kc);
  for (const c of clients) {
    let slot = c.attributes[SLOT_ATTR];
    if (!slot) {
      slot = slots.find((n) => !held.includes(n));
      if (!slot) throw new RecipeError(`adapter recipe ${recipe.version}: no free slot for client ${c.clientId}`);
      held.push(slot);
    }
    const want = clientFields(recipe, slot);
    const diffs = Object.keys(want).filter((k) => k !== "attributes" && c[k] !== want[k])
      .concat(Object.keys(want.attributes).filter((k) => c.attributes?.[k] !== want.attributes[k]).map((k) => `attributes.${k}`));
    if (diffs.length) await act(`adapter client ${c.clientId}: set ${diffs.join(",")}`, () => kc.call("PUT", `/clients/${c.id}`, { ...c, ...want, attributes: { ...c.attributes, ...want.attributes } }));
    for (const m of c.protocolMappers ?? []) await act(`adapter client ${c.clientId}: remove client mapper ${m.name}`, () => kc.call("DELETE", `/clients/${c.id}/protocol-mappers/models/${m.id}`));
    const lists = scopeLists(recipe, slot);
    for (const [kind, names] of [["default", lists.defaults], ["optional", lists.optional]]) {
      const have = (await kc.call("GET", `/clients/${c.id}/${kind}-client-scopes`)).map((s) => s.name);
      for (const n of have.filter((x) => !names.includes(x))) await act(`adapter client ${c.clientId}: remove ${kind} scope ${n}`, () => kc.call("DELETE", `/clients/${c.id}/${kind}-client-scopes/${ids[n]}`));
      for (const n of names.filter((x) => !have.includes(x))) await act(`adapter client ${c.clientId}: add ${kind} scope ${n}`, () => kc.call("PUT", `/clients/${c.id}/${kind}-client-scopes/${ids[n]}`));
    }
  }
  const wanted = new Set(slots.map((n) => slotScope(recipe, n)));
  for (const s of scopes.filter((x) => !wanted.has(x.name))) await act(`adapter scope ${s.name}: delete (not a slot of recipe ${recipe.version})`, () => kc.call("DELETE", `/client-scopes/${s.id}`));
  return actions;
}
