// Run once on the disposable "deploy/kind/up.sh all-in-one" cluster, after cluster.mjs.
// The test revokes the label worker permanently and leaves the renderer running.
// It uses real service-account assertions, the administration API and the chart's Job.
import { execFileSync, spawn } from "node:child_process";
import { createHash, randomBytes } from "node:crypto";
import { readFileSync } from "node:fs";
import { fileURLToPath } from "node:url";

const root = fileURLToPath(new URL("../../", import.meta.url));
const cluster = process.env.KIND_CLUSTER;
if (!cluster || (process.env.KUBE_CONTEXT && process.env.KUBE_CONTEXT !== `kind-${cluster}`)) {
  throw new Error("Set KIND_CLUSTER to a disposable all-in-one kind cluster");
}
const ns = process.env.VICTUAL_NAMESPACE ?? "victual";
const args = ["--context", "kind-" + cluster, "-n", ns];
const run = (program, argv, input) => execFileSync(program, argv, { input, cwd: root, encoding: "utf8", stdio: "pipe", timeout: 100000 }).trim();
if (!run("kind", ["get", "clusters"]).split("\n").includes(cluster)) {
  throw new Error("The requested cluster must be a local kind cluster");
}
const kubectl = (...argv) => run("kubectl", [...args, ...argv]);
const sql = query => run("kubectl", [...args, "exec", "-i", "deploy/victual-postgres", "--",
  "psql", "-U", "postgres", "-d", "victual", "-v", "ON_ERROR_STOP=1", "-qAt"], query);
const worker = "victual-label-worker", renderer = "victual-label-renderer", disabler = "victual-workload-disabler";
const forwards = [];

function forward(service, port) {
  const proc = spawn("kubectl", [...args, "port-forward", "--address=127.0.0.1", "svc/" + service, port + ":8080"], { stdio: ["ignore", "pipe", "ignore"] });
  forwards.push(proc);
  return new Promise((resolve, reject) => {
    const timer = setTimeout(() => reject(new Error("forward timeout")), 20000);
    proc.once("exit", () => { clearTimeout(timer); reject(new Error("forward closed")); });
    proc.stdout.once("data", () => { clearTimeout(timer); resolve(); });
  });
}

// Restrict the admin calls to the loopback port forwarded below, even if the
// operator's shell also has a production Keycloak environment.
for (const key of Object.keys(process.env)) {
  if (key.startsWith("KEYCLOAK_ADMIN_")) delete process.env[key];
}
const admin = readFileSync(root + "deploy/kind/.secrets/keycloak-admin.env", "utf8");
process.env.ADMIN_PASS = /^KEYCLOAK_ADMIN_PASSWORD=(.+)$/m.exec(admin)[1];
const { kc, ENV, ISSUER, assertion, tokenCall } = await import("./lib.mjs");

async function identity(client_id) {
  const [{ id }] = await kc.call("GET", "/clients?clientId=" + client_id);
  const { id: subject } = await kc.call("GET", "/clients/" + id + "/service-account-user");
  return { id, subject, client_id };
}

// As in deploy/keycloak/README.md. Selecting the Clients type alone would grant
// access to every client. Check the negative case with the actual worker token.
async function restrictAdministration(target) {
  await kc.call("PUT", "", { adminPermissionsEnabled: true });
  const [adminClient] = await kc.call("GET", "/clients?clientId=admin-permissions");
  const authz = "/clients/" + adminClient.id + "/authz/resource-server";
  const user = await kc.call("POST", authz + "/policy/user", {
    name: "Workload disabler", type: "user", users: [(await identity(disabler)).subject], logic: "POSITIVE", decisionStrategy: "UNANIMOUS",
  });
  const scopes = (await kc.call("GET", authz + "/scope")).filter(s => ["view", "manage"].includes(s.name)).map(s => s.id);
  if (scopes.length !== 2) throw new Error("Missing admin scopes");
  await kc.call("POST", authz + "/permission/scope", {
    name: "Manage only the label worker", type: "scope", resourceType: "Clients",
    policies: [user.id], resources: [target.id], scopes, logic: "POSITIVE", decisionStrategy: "UNANIMOUS",
  });
}

function install(target) {
  const tag = process.env.VICTUAL_IMAGE_TAG || JSON.parse(readFileSync(root + "version.json", "utf8")).Version;
  const manifest = run("helm", ["template", "victual", "deploy/helm/victual", "-n", ns,
    "-f", "deploy/kind/values.yaml", "-f", "deploy/kind/oauth.yaml", "--set-string", "image.tag=" + tag,
    "--set-json", "workloadDisabler=" + JSON.stringify({ enabled: true, targets: [target] }),
    "--show-only", "templates/workload-disabler.yaml"]);
  run("kubectl", [...args, "create", "-f", "-"], manifest);
  // Exercise the CronJob template at known points without the minute timer racing this test.
  kubectl("patch", "cronjob/" + disabler, "-p", '{"spec":{"suspend":true}}');
  for (const name of [worker, renderer]) kubectl("create", "serviceaccount", name);
}

function job(name) {
  kubectl("create", "job", name, "--from=cronjob/" + disabler);
  kubectl("wait", "--for=condition=complete", "job/" + name, "--timeout=90s");
}

async function issue(client_id, expected = 200) {
  const jwt = kubectl("create", "token", client_id, "--duration=10m", "--audience=" + ISSUER);
  const reply = await tokenCall({ grant_type: "client_credentials", client_id, ...assertion(jwt) });
  if (reply.status !== expected || Boolean(reply.body.access_token) !== (expected === 200)) throw new Error("Unexpected token response");
  return reply.body.access_token;
}

const key = randomBytes(25).toString("hex"), hash = createHash("sha256").update(key).digest("hex");
async function write(path, body, expected = 200) {
  const reply = await fetch(ENV.VICTUAL_API_AUDIENCE + "/service-accounts" + path, {
    method: "POST", headers: { "victual-api-key": key, "content-type": "application/json" }, body: JSON.stringify(body),
  });
  if (reply.status !== expected) throw new Error("Unexpected write status");
  if (expected === 200) return reply.json();
}
async function read(token, entity, expected) {
  const reply = await fetch(ENV.VICTUAL_API_AUDIENCE + "/objects/" + entity, { headers: { authorization: "Bearer " + token } });
  if (reply.status !== expected) throw new Error("Unexpected read status");
}

let stage = "connect to the disposable cluster", inserted = false;
try {
  await forward("victual", 8080);
  await forward("keycloak", 8180);
  const target = await identity(worker);
  stage = "configure the restricted admin permission and the workload Job";
  await restrictAdministration(target);
  install(target);

  stage = "check that the disabler cannot update the renderer";
  const other = (await identity(renderer)).id;
  const refused = await fetch(kc.base + "/admin/realms/victual/clients/" + other, {
    method: "PUT", headers: { authorization: "Bearer " + await issue(disabler), "content-type": "application/json" },
    body: JSON.stringify({ enabled: true }),
  });
  if (refused.status !== 403) {
    stage += ` (expected HTTP 403, got ${refused.status})`;
    throw new Error("Renderer access");
  }
  console.log("pass  W1  Keycloak refused the disabler permission to update the renderer");

  stage = "bind the worker through the Victual API";
  sql(`INSERT INTO api_keys (api_key, user_id, expires, key_type)
    SELECT '${hash}', min(id), now() + interval '10 minutes', 'default' FROM users;`);
  inserted = true;
  const account = await write("", { name: "Workload test" });
  const pkg = "kind-worker";
  const { version } = await write("/packages", { package: pkg, permissions: ["LOCATIONS_READ"] });
  const credential = await write("/credentials", { service_account_id: account.created_object_id,
    client_id: worker, subject: target.subject, package: pkg, version });
  stage = "verify the package with a real service token";
  const token = await issue(worker);
  await read(token, "locations", 200);
  await read(token, "products", 403);
  console.log("pass  W2  A token with a pinned location read cannot read products");

  stage = "revoke the local binding before running the disabler";
  await write("/credentials/revoke", { credential_id: credential.created_object_id }, 204);
  await read(token, "locations", 401);
  await read(await issue(worker), "locations", 401);
  console.log("pass  W3  Revocation blocks existing and newly issued tokens before the Job runs");

  stage = "complete the chart's disablement Job";
  job("disable-worker");
  stage = "repeat the chart's disablement Job";
  job("disable-worker-again");
  stage = "verify the revoked and unrelated clients";
  if ((await kc.call("GET", "/clients/" + target.id)).enabled !== false) throw new Error("Worker still enabled");
  await issue(worker, 401);
  await issue(renderer);
  console.log("pass  W4  Both Jobs completed, only the renderer can still obtain a token");
} catch {
  // A child process or admin error can contain credentials or response bodies.
  console.error("FAIL  Workload revocation could not " + stage);
  process.exitCode = 1;
} finally {
  for (const proc of forwards) proc.kill();
  if (inserted) {
    try {
      sql(`DELETE FROM api_keys WHERE api_key = '${hash}';`);
    } catch {
      console.error("FAIL  Could not remove the temporary Victual API key");
      process.exitCode = 1;
    }
  }
}
