// Shared set-up for the ADR-0055 acceptance spike: the realm rebuilt from the committed
// configuration, with one account that may use the password form. The instance must hold no real data.
import { randomBytes } from "node:crypto";
import { ENV, KC, REALM, kc, reconcileCli, tokenCall } from "../../keycloak-config/lib.mjs";

/** The test account's password, generated per run and never written down. */
export const PASSWORD = randomBytes(12).toString("hex");
/** The client whose clientId is `n`, or undefined. */
export const clientByName = async (n) => (await kc.call("GET", `/clients?clientId=${encodeURIComponent(n)}`))[0];
/** The client scope named `n`, or undefined. */
export const scopeByName = async (n) => (await kc.call("GET", "/client-scopes")).find((s) => s.name === n);

/** Deletes the realm, applies deploy/keycloak to an empty one, and adds the user alice. */
export async function rebuild() {
  const m = await tokenCall({ grant_type: "password", client_id: "admin-cli", username: "admin", password: ENV.KEYCLOAK_ADMIN_PASSWORD }, "master");
  await fetch(`${KC}/admin/realms/${REALM}`, { method: "DELETE", headers: { Authorization: `Bearer ${m.body.access_token}` } });
  const r = await reconcileCli();
  if (r.code !== 0) throw new Error(`reconcile: ${r.stderr}`);
  await kc.call("POST", "/users", { username: "alice", email: "alice@example.invalid", emailVerified: true, firstName: "A", lastName: "L", enabled: true, credentials: [{ type: "password", value: PASSWORD, temporary: false }] });
  const [u] = await kc.call("GET", "/users?username=alice");
  await kc.call("POST", `/users/${u.id}/role-mappings/realm`, [await kc.call("GET", "/roles/victual-local-login")]);
}

/** The adapter client's id in the realm. */
const ADAPTER = "victual-registration-adapter";
/** The client scopes a registered MCP client may hold, besides its grant scope. */
export const REGISTRABLE = ["victual-mcp-audience", "victual-groups", "victual:read", "victual:shopping", "victual:stock", "victual:catalog"];
/** Replaces the adapter's realm-management roles, in the role mapping and the client's scope mapping. */
export async function setAdapterRoles(names) {
  const rm = await clientByName("realm-management"), c = await clientByName(ADAPTER);
  const user = await kc.call("GET", `/clients/${c.id}/service-account-user`);
  const all = await kc.call("GET", `/clients/${rm.id}/roles`);
  for (const base of [`/users/${user.id}/role-mappings/clients/${rm.id}`, `/clients/${c.id}/scope-mappings/clients/${rm.id}`]) {
    const have = await kc.call("GET", base);
    if (have.length) await kc.call("DELETE", base, have);
    if (names.length) await kc.call("POST", base, all.filter((r) => names.includes(r.name)));
  }
  return user;
}
/** Adds one client-policy profile and a policy that applies it under `condition`. */
export async function addPolicy(name, executors, condition) {
  const prof = await kc.call("GET", "/client-policies/profiles"), pol = await kc.call("GET", "/client-policies/policies");
  await kc.call("PUT", "/client-policies/profiles", { profiles: [...prof.profiles, { name, description: "spike", executors }] });
  await kc.call("PUT", "/client-policies/policies", { policies: [...pol.policies, { name, description: "spike", enabled: true, conditions: [condition], profiles: [name] }] });
}

/**
 * The "dcr" design: the adapter holds only create-client, authenticated registration may attach only
 * the listed scopes, and a client policy forces consent, PKCE and safe redirects. An administrator
 * creates the grant scope `victual-grant:<name>` beforehand and links it to the sidecar. Returns that
 * scope's name.
 */
export async function limitAdapterToRegistration(name) {
  const sidecar = await clientByName("victual-mcp"), slot = `victual-grant:${name}`;
  await kc.call("POST", "/client-scopes", { name: slot, protocol: "openid-connect", attributes: { "include.in.token.scope": "true", "display.on.consent.screen": "false" },
    protocolMappers: [{ name: "victual-grant-client", protocol: "openid-connect", protocolMapper: "oidc-hardcoded-claim-mapper", config: { "claim.name": "victual_client", "claim.value": name, "jsonType.label": "String", "access.token.claim": "true", "introspection.token.claim": "true", "lightweight.claim": "true" } }] });
  await kc.call("PUT", `/clients/${sidecar.id}/optional-client-scopes/${(await scopeByName(slot)).id}`);
  const comps = await kc.call("GET", "/components?type=org.keycloak.services.clientregistration.policy.ClientRegistrationPolicy");
  const allowed = comps.find((c) => c.subType === "authenticated" && c.providerId === "allowed-client-templates");
  await kc.call("PUT", `/components/${allowed.id}`, { ...allowed, config: { "allow-default-scopes": ["true"], "allowed-client-scopes": [...REGISTRABLE, slot] } });
  await addPolicy("spike-dcr", [
    { executor: "pkce-enforcer", configuration: { "auto-configure": true } },
    { executor: "consent-required", configuration: { "auto-configure": true } },
    { executor: "full-scope-disabled", configuration: { "auto-configure": true } },
    { executor: "secure-client-uris-pattern", configuration: { "client-uri-fields": ["redirectUris"], "allowed-patterns": ["^https://[a-zA-Z0-9.-]+(:[0-9]+)?/[^*]*$", "^http://(localhost|127\\.0\\.0\\.1|\\[::1\\])(:[0-9]+)?/[^*]*$"] } },
  ], { condition: "client-updater-context", configuration: { "update-client-source": ["ByAuthenticatedUser", "ByInitialAccessToken", "ByRegistrationAccessToken"] } });
  await setAdapterRoles(["create-client"]);
  return slot;
}
