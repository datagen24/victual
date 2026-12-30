// Gate E of ADR-0055 (plan 47 piece 6): two Keycloak replicas behind the chart's Service, on kind.
// The cases are those of .devtools/spikes/oauth-keycloak/ha.mjs, run here against the all-in-one
// pair: the real realm, a client registered through Victual, and Kubernetes' own service-account
// tokens. Then a backup and restore of Keycloak's database. Prints one line per case and exits 1
// when one fails. README.md, "Two replicas on kind", says how to run it.
//
// It kills Keycloak pods and drops Keycloak's database, so it runs only on a kind context.
import { execFileSync, spawn } from "node:child_process";
import { randomBytes } from "node:crypto";
import { readFileSync } from "node:fs";
import http from "node:http";

const CLUSTER = process.env.KIND_CLUSTER ?? "kind-cluster", NAMESPACE = process.env.VICTUAL_NAMESPACE ?? "victual";
const ENGINE = process.env.KIND_EXPERIMENTAL_PROVIDER ?? "podman";
const KUBE = ["--context", `kind-${CLUSTER}`, "-n", NAMESPACE];
const NODE = `${CLUSTER}-control-plane`;

const secrets = ["keycloak-admin", "keycloak-realm"].flatMap((name) =>
  readFileSync(new URL(`../../deploy/kind/.secrets/${name}.env`, import.meta.url), "utf8").trim().split("\n").map((l) => l.split("=")));
Object.assign(process.env, Object.fromEntries(secrets));
process.env.ADMIN_PASS = process.env.KEYCLOAK_ADMIN_PASSWORD;
const L = await import("./lib.mjs");
const A = await import("../../deploy/keycloak/adapter.mjs");

const run = (command, args, options = {}) => execFileSync(command, args, { encoding: "utf8", maxBuffer: 1 << 28, stdio: ["pipe", "pipe", "pipe"], ...options });
const kubectl = (...args) => run("kubectl", [...KUBE, ...args]).trim();
const postgres = (command, args, options) => run("kubectl", [...KUBE, "exec", "-i", "deploy/victual-postgres", "--", command, "-U", "postgres", ...args], options);
const sql = (database, query) => postgres("psql", ["-d", database, "-v", "ON_ERROR_STOP=1", "-Atc", query]).trim();

let failed = 0;
/** Records a case: `test` returns [passed, what was seen]. */
async function kase(name, test) {
  const started = Date.now();
  let ok, seen;
  try { [ok, seen] = await test(); } catch (e) { [ok, seen] = [false, e.stack]; }
  if (!ok) failed++;
  console.log(`${ok ? "pass" : "FAIL"}  ${name}: ${seen} (${Math.round((Date.now() - started) / 1000)} s)`);
}
/** Repeats `ready` until it returns something, for `seconds`. */
async function wait(what, ready, seconds = 120) {
  for (const end = Date.now() + seconds * 1000; Date.now() < end; await L.sleep(500)) {
    const value = await Promise.resolve().then(ready).catch(() => null);
    if (value) return value;
  }
  throw new Error(`${what} did not become ready`);
}

const forwards = new Map();
/** The local port of a port-forward to `target`, kept for the run. */
async function forward(target, remote, local = "") {
  if (!forwards.has(target)) {
    const child = spawn("kubectl", [...KUBE, "port-forward", target, `${local}:${remote}`], { stdio: ["ignore", "pipe", "ignore"] });
    let out = "";
    child.stdout.on("data", (chunk) => (out += chunk));
    forwards.set(target, { child, port: wait(`port-forward to ${target}`, () => /127\.0\.0\.1:(\d+)/.exec(out)?.[1], 20) });
  }
  return forwards.get(target).port;
}

// --- The address a browser and Victual's settings use, localhost:8180. A request goes through the
// chart's Service unless `route` names a pod. The Service is a NodePort for the run, so that this
// machine can reach what kube-proxy balances; every request is a connection of its own.
const nodeAddress = run(ENGINE, ["inspect", "-f", "{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}", NODE]).trim();
kubectl("patch", "service", "keycloak", "-p", '{"spec":{"type":"NodePort"}}');
const nodePort = kubectl("get", "service", "keycloak", "-o", "jsonpath={.spec.ports[0].nodePort}");
let route = null, retries = 0;
const served = new Map();
/** Sends one request; an error before the connection is up carries `unsent`. */
const send = (host, port, req, body) => new Promise((resolve, reject) => {
  let connected = false;
  const up = http.request({ host, port, method: req.method, path: req.url, headers: { ...req.headers, connection: "close" }, agent: false }, resolve);
  const timer = setTimeout(() => up.destroy(new Error("no connection within a second")), 1000);
  up.on("socket", (socket) => socket.on("connect", () => { connected = true; clearTimeout(timer); }));
  up.on("error", (error) => { clearTimeout(timer); reject(Object.assign(error, { unsent: !connected })); });
  up.end(body);
});
const proxy = http.createServer(async (req, res) => {
  const chunks = [];
  for await (const chunk of req) chunks.push(chunk);
  // An ingress tries again when it could not connect, and so does this. It never repeats a request
  // that a pod may have seen.
  for (const end = Date.now() + 30_000; ; retries++) {
    try {
      const [host, port] = route ? ["127.0.0.1", await forward(route, 8080)] : [nodeAddress, nodePort];
      const up = await send(host, port, req, Buffer.concat(chunks));
      res.writeHead(up.statusCode, up.headers);
      up.pipe(res);
      return;
    } catch (error) {
      if (!error.unsent || Date.now() > end) {
        res.writeHead(502).end(String(error));
        return;
      }
      await L.sleep(100);
    }
  }
});
await new Promise((resolve) => proxy.listen(8180, "127.0.0.1", resolve));
/** Runs `fn` with every request sent to one pod. */
async function via(pod, fn) { route = `pod/${pod}`; try { return await fn(); } finally { route = null; } }

// --- The pods
const pods = () => JSON.parse(kubectl("get", "pods", "-l", "app.kubernetes.io/name=keycloak", "-o", "json")).items
  .filter((p) => !p.metadata.deletionTimestamp && p.status.conditions?.some((c) => c.type === "Ready" && c.status === "True"))
  .map((p) => p.metadata.name).sort();
/** The members in the last cluster view a pod logged; ISPN000093 is one that two clusters merged into. */
const members = (pod) => Number([...kubectl("logs", pod).matchAll(/ISPN00009[34].*?\((\d+)\)\s*\[/g)].at(-1)?.[1] ?? 0);
/** Two ready pods that see each other; returns their names. */
const pair = () => wait("a cluster of two", () => { const now = pods(); return now.length === 2 && now.every((p) => members(p) === 2) && now; }, 240);
const containerId = (pod) => kubectl("get", "pod", pod, "-o", "jsonpath={.status.containerStatuses[0].containerID}").replace("containerd://", "");
const onNode = (command, ...args) => run(ENGINE, ["exec", NODE, command, ...args]);
/** The container's process id on the node, or undefined once it has exited. */
const running = (id) => onNode("ctr", "-n", "k8s.io", "task", "ls").split("\n").find((l) => l.startsWith(id) && /RUNNING/.test(l))?.split(/\s+/)[1];
/**
 * SIGKILLs the pods' processes, then removes the pods. The process is gone before the pod is: its
 * connections close, as after a crash. Deleting first can take the network away before that, which
 * is the other kind of loss, `vanish`.
 */
function kill(...names) {
  const ids = names.map(containerId);
  for (const id of ids) onNode("ctr", "-n", "k8s.io", "task", "kill", "-s", "SIGKILL", id);
  while (ids.some(running)) { /* each look takes long enough */ }
  kubectl("delete", "pod", ...names, "--grace-period=0", "--force");
}
/** Cuts the pod's network and then removes it, as when its node loses power: nobody is told. */
function vanish(name) {
  onNode("nsenter", "-t", running(containerId(name)), "-n", "ip", "link", "set", "eth0", "down");
  kubectl("delete", "pod", name, "--grace-period=0", "--force");
}

const RUN = randomBytes(4).toString("hex");
const username = `cluster-${RUN}`, password = randomBytes(12).toString("hex");
const VICTUAL = L.ENV.VICTUAL_API_AUDIENCE.replace(/\/api$/, ""), SIDECAR = L.ENV.VICTUAL_MCP_AUDIENCE;
let person;
const status = (r) => (r.body.access_token ? `${r.status} token` : `${r.status} ${r.body.error}: ${r.body.error_description}`);

try {
  await forward("service/victual", 8080, 8080);
  await forward("service/victual-mcp", 3000, 3000);
  let [a, b] = await pair();
  // Two pods that merged after a split notice a crash only by the missing heartbeat (H9 leaves such
  // a pair), so the cases start from one that joined normally
  if ([a, b].some((pod) => kubectl("logs", pod).includes("ISPN000093"))) {
    kubectl("rollout", "restart", "deployment/keycloak");
    kubectl("rollout", "status", "deployment/keycloak", "--timeout=120s");
    [a, b] = await pair();
  }

  await L.kc.call("POST", "/users", { username, enabled: true, email: `${username}@example.invalid`, emailVerified: true, firstName: "A", lastName: "B", credentials: [{ type: "password", value: password, temporary: false }] });
  [person] = await L.kc.call("GET", `/users?username=${username}&exact=true`);
  sql("victual", `INSERT INTO user_identities (issuer, subject, user_id) SELECT '${L.ISSUER}', '${person.id}', min(id) FROM users`);
  // What an earlier run registered stops counting towards the hourly limit
  sql("victual", "UPDATE oauth_clients SET created_at = created_at - interval '61 minutes'");

  const { registration_endpoint: REGISTER } = await (await fetch(`${L.ISSUER}/.well-known/oauth-authorization-server`)).json();
  const registered = await fetch(REGISTER, {
    method: "POST", headers: { "content-type": "application/json" },
    body: JSON.stringify({ client_name: `Cluster ${RUN}`, redirect_uris: [L.REDIRECT], token_endpoint_auth_method: "none", scope: "victual:read.base" }),
  });
  const { client_id: CLIENT } = await registered.json();
  await kase("a client registers through Victual, which uses its Kubernetes token at Keycloak", async () =>
    [REGISTER === `${VICTUAL}/oauth/register` && registered.status === 201, `${REGISTER} ${registered.status}`]);

  const params = { scope: "openid victual:read.base", resource: SIDECAR };
  /** Signs in from the start, and consents when asked. */
  const code = async () => {
    const page = await L.browserLogin({ clientId: CLIENT, params, steps: [{ username, password }] });
    if (!page.code) throw new Error(`login: ${page.error} ${page.text}`);
    return page;
  };
  const grant = async () => {
    const answer = await L.redeem(await code(), CLIENT);
    if (!answer.body.access_token) throw new Error(`redeem: ${status(answer)}`);
    return answer.body;
  };
  const refresh = (token) => L.tokenCall({ grant_type: "refresh_token", client_id: CLIENT, refresh_token: token });
  const consents = async () => (await L.kc.call("GET", `/users/${person.id}/consents`)).map((c) => c.clientId);
  /** Makes the next login show the consent screen again. */
  const forget = async () => { if ((await consents()).includes(CLIENT)) await L.kc.call("DELETE", `/users/${person.id}/consents/${CLIENT}`); };
  /** One tool call at the sidecar with a user's token. */
  const tool = async (token) => {
    const answer = await fetch(SIDECAR, {
      method: "POST",
      headers: { "content-type": "application/json", accept: "application/json, text/event-stream", "mcp-protocol-version": "2025-11-25", authorization: `Bearer ${token}` },
      body: JSON.stringify({ jsonrpc: "2.0", id: 1, method: "tools/call", params: { name: "stock_overview", arguments: {} } }),
    });
    return { status: answer.status, text: await answer.text() };
  };
  const works = ({ status: s, text }) => s === 200 && !/"isError":true/.test(text) && /"result"/.test(text);

  await kase("H0 the replicas form one cluster", async () => {
    const rows = sql("keycloak", "SELECT count(*) FROM jgroups_ping");
    return [rows === "2", `${a} and ${b} see 2 members; ${rows} rows in jgroups_ping`];
  });

  await kase("H1 six logins with consent through the Service", async () => {
    const seen = [];
    for (let i = 0; i < 6; i++) {
      await forget();
      const page = await code();
      seen.push(page.consent?.length > 0 && (await L.redeem(page, CLIENT)).body.access_token ? "token" : "none");
    }
    return [seen.every((x) => x === "token"), seen.join(" ")];
  });

  await kase("H1x a login whose every step changes the replica", async () => {
    // The route changes with each request, so no step reaches the pod that served the last
    await forget();
    let turn = 0;
    const alternate = (req, res) => { route = `pod/${[a, b][turn++ % 2]}`; };
    proxy.prependListener("request", alternate);
    try {
      const answer = await L.redeem(await code(), CLIENT);
      return [Boolean(answer.body.access_token) && turn >= 4, `${status(answer)}; ${turn} requests, alternating`];
    } finally { proxy.off("request", alternate); route = null; }
  });

  await kase("H2 refresh rotation and reuse across replicas", async () => {
    const g = await grant();
    const first = await via(a, () => refresh(g.refresh_token)), second = await via(b, () => refresh(first.body.refresh_token));
    const reuse = await via(a, () => refresh(first.body.refresh_token)), newest = await via(b, () => refresh(second.body.refresh_token));
    return [first.body.access_token && second.body.access_token && !reuse.body.access_token && !newest.body.access_token,
      `on a ${status(first)}; on b ${status(second)}; reuse on a ${status(reuse)}; newest on b ${status(newest)}`];
  });

  await kase("H3 a token revoked on one replica is refused on the other", async () => {
    const g = await grant();
    const revoked = await via(a, () => fetch(`${L.ISSUER}/protocol/openid-connect/revoke`, { method: "POST", body: new URLSearchParams({ token: g.refresh_token, token_type_hint: "refresh_token", client_id: CLIENT }) }));
    const after = await via(b, () => refresh(g.refresh_token));
    return [revoked.status === 200 && !after.body.access_token, `revoke on a ${revoked.status}; refresh on b ${status(after)}`];
  });

  await kase("H4 both replicas list the same sessions, and one deleted on b ends on a", async () => {
    const g = await grant(), { sid } = L.claims(g.access_token);
    const list = async () => (await L.kc.call("GET", `/users/${person.id}/sessions`)).map((s) => s.id).sort().join();
    const onA = await via(a, list), onB = await via(b, list);
    await via(b, () => L.kc.call("DELETE", `/sessions/${sid}`));
    const after = await via(a, () => refresh(g.refresh_token));
    return [onA === onB && onA.includes(sid) && !after.body.access_token, `${onA.split(",").length} sessions on each; refresh on a after the deletion ${status(after)}`];
  });

  await kase("H5 a token from one replica is exchanged on the other, and Victual accepts it", async () => {
    const user = await via(a, grant);
    const exchanged = await via(b, () => L.tokenCall({
      grant_type: L.TX, client_id: "victual-mcp", ...L.assertion(kubectl("create", "token", "victual-mcp", `--audience=${L.ISSUER}`, "--duration=600s")),
      subject_token: user.access_token, subject_token_type: L.AT, requested_token_type: L.AT, audience: L.ENV.VICTUAL_API_AUDIENCE,
      // The sidecar passes the client's grant scope on, which tells Victual which app is calling
      scope: ["victual:read.base", ...user.scope.split(" ").filter((name) => name.startsWith("victual-grant:"))].join(" "),
    }));
    const api = await fetch(`${L.ENV.VICTUAL_API_AUDIENCE}/user`, { headers: { authorization: `Bearer ${exchanged.body.access_token}` } });
    const sidecar = await tool(user.access_token);
    return [api.status === 200 && works(sidecar), `exchange on b ${status(exchanged)}; /api/user ${api.status}; the sidecar's own exchange ${sidecar.status}`];
  });

  /** Kills a pod; returns a reader for the connections that had to be tried again since. */
  const lose = (pod) => { const before = retries; kill(pod); return () => `${retries - before} connection retries`; };

  await kase("H6 a pod lost between the login form and the password", async () => {
    let seen;
    // browserLogin asks for the first step once it has the form, and so after `a` has served it
    const steps = function* () { seen = lose(a); route = null; yield { username, password }; };
    route = `pod/${a}`;
    const page = await L.browserLogin({ clientId: CLIENT, params, steps: steps() });
    if (!page.code) return [false, `${page.error} ${page.text}; ${seen()}`];
    const answer = await L.redeem(page, CLIENT);
    return [Boolean(answer.body.access_token), `${status(answer)}; ${seen()}`];
  });
  await kase("H6r a new pod joins", async () => { [a, b] = await pair(); return [true, `${a} and ${b} see 2 members`]; });

  await kase("H7 a pod lost between the code and its redemption", async () => {
    const page = await via(b, code), seen = lose(b);
    const answer = await L.redeem(page, CLIENT);
    return [Boolean(answer.body.access_token), `${status(answer)}; ${seen()}`];
  });
  [a, b] = await pair();

  await kase("H8 a pod lost with the grant it issued", async () => {
    const g = await via(a, grant), seen = lose(a);
    const next = await refresh(g.refresh_token), used = await tool(next.body.access_token);
    const old = a;
    [a, b] = await pair();
    const fresh = kubectl("get", "pods", "-l", "app.kubernetes.io/name=keycloak", "--sort-by=.metadata.creationTimestamp", "-o", "name").split("\n").at(-1).replace("pod/", "");
    const stale = await via(fresh, () => refresh(g.refresh_token));
    return [Boolean(next.body.access_token) && works(used) && fresh !== old && !stale.body.access_token,
      `refresh ${status(next)}; tool call ${used.status}; ${seen()}; the used token on the new pod ${status(stale)}`];
  });

  await kase("N1 a pod that vanishes without a word loses no grant", async () => {
    // Each grant is refreshed while the survivor still waits for the pod, and again with whichever
    // token the client is left with
    const grants = [];
    for (let i = 0; i < 6; i++) grants.push(await via([a, b][i % 2], grant));
    vanish(a);
    const start = Date.now(), since = () => `${Math.round((Date.now() - start) / 1000)} s`;
    const during = await Promise.all(grants.map(async (g) => ({ g, answer: await refresh(g.refresh_token).catch((e) => ({ status: 0, body: { error: String(e) } })), at: since() })));
    const login = await wait("a login", () => grant().then(since), 120);
    [a, b] = await pair();
    const after = await Promise.all(during.map(({ g, answer }) => refresh(answer.body.refresh_token ?? g.refresh_token)));
    return [after.every((r) => r.body.access_token), `refreshed at once: ${during.map(({ answer, at }) => `${answer.body.access_token ? "token" : status(answer)} after ${at}`).join(", ")}; the first login after ${login}; refreshed again: ${after.map(status).join(", ")}`];
  });

  await kase("H9 both pods lost at once", async () => {
    const g = await grant();
    kill(a, b);
    [a, b] = await pair();
    const next = await refresh(g.refresh_token), kept = await consents();
    return [Boolean(next.body.access_token) && kept.includes(CLIENT), `refresh ${status(next)}; consent kept: ${kept.includes(CLIENT)}`];
  });

  await kase("B1 a backup of Keycloak's database is restored", async () => {
    const g = await grant();
    // As deploy/keycloak/README.md says: the backup while Keycloak runs, the restore while it does not
    const dump = postgres("pg_dump", ["-Fc", "keycloak"], { encoding: "buffer" });
    kubectl("scale", "deployment/keycloak", "--replicas=0");
    kubectl("wait", "--for=delete", "pod", "-l", "app.kubernetes.io/name=keycloak", "--timeout=90s");
    sql("postgres", "DROP DATABASE keycloak WITH (FORCE)");
    sql("postgres", "CREATE DATABASE keycloak OWNER keycloak");
    sql("postgres", "REVOKE ALL ON DATABASE keycloak FROM PUBLIC");
    postgres("pg_restore", ["--exit-on-error", "-d", "keycloak"], { input: dump });
    kubectl("scale", "deployment/keycloak", "--replicas=2");
    [a, b] = await pair();
    const next = await refresh(g.refresh_token), used = await tool(next.body.access_token);
    const slot = (await L.kc.call("GET", `/clients?clientId=${CLIENT}`))[0]?.attributes[A.SLOT_ATTR];
    return [Boolean(next.body.access_token) && works(used) && Boolean(slot), `${dump.length} bytes; the client is there with ${slot}; refresh ${status(next)}; tool call ${used.status}`];
  });
} catch (error) {
  failed++;
  console.error(error);
} finally {
  if (person) await L.kc.call("DELETE", `/users/${person.id}`).catch(() => {});
  kubectl("patch", "service", "keycloak", "-p", '{"spec":{"type":"ClusterIP"}}');
  kubectl("scale", "deployment/keycloak", "--replicas=2");
  for (const { child } of forwards.values()) child.kill();
}
process.exit(failed ? 1 : 0);
