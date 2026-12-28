// ADR-0055 prerequisite 9: do parallel refreshes with one refresh token leave a second live family?
// Usage: node concurrent.mjs single [rounds]   against the instance on :8180
//        node concurrent.mjs ha [rounds]       against the replicas on :8183 and :8184 (run.sh ha-up;
//                                              the instance on :8180 must be stopped)
// Each round is its own login session. `width` refreshes leave together with the same token. Every
// refresh token issued by the race is then tried in turn, and each success is a live family.
import http from "node:http";
import { mkdirSync, writeFileSync } from "node:fs";
import { REALM, browserLogin, kc, redeem } from "../../keycloak-config/lib.mjs";
import { loadRecipe, registerMcpClient } from "../../../deploy/keycloak/adapter.mjs";
import { PASSWORD, clientByName, rebuild } from "./common.mjs";

const mode = process.argv[2] ?? "single", rounds = Number(process.argv[3] ?? 200);
const nodes = mode === "ha" ? [8183, 8184] : [8180];
const CLIENT = "mcp-race";
if (mode === "ha") {
  // Admin calls and logins use :8180 as a Service would; the raced requests name a replica directly.
  let turn = 0;
  const proxy = http.createServer((req, res) => {
    const up = http.request({ host: "127.0.0.1", port: nodes[turn++ % 2], method: req.method, path: req.url, headers: req.headers }, (r) => { res.writeHead(r.statusCode, r.headers); r.pipe(res); });
    up.on("error", (e) => { res.writeHead(502); res.end(String(e)); });
    req.pipe(up);
  });
  await new Promise((r) => proxy.listen(8180, "127.0.0.1", r));
}
/** One refresh at replica `port`; returns { status, rt, error }. */
async function refresh(port, rt) {
  const r = await fetch(`http://127.0.0.1:${port}/realms/${REALM}/protocol/openid-connect/token`, { method: "POST", body: new URLSearchParams({ grant_type: "refresh_token", client_id: CLIENT, refresh_token: rt }) });
  const b = await r.json().catch(() => ({}));
  return { status: r.status, rt: b.refresh_token, error: b.error_description ?? b.error };
}
/** Logs alice in to a fresh session and returns its first refresh token. */
async function login() {
  const l = await browserLogin({ clientId: CLIENT, params: { scope: "openid victual:read" }, steps: [{ username: "alice", password: PASSWORD }] });
  if (!l.code) throw new Error(`login: ${l.error} ${l.text}`);
  return (await redeem(l, CLIENT)).body.refresh_token;
}
/** One race; returns { winners, live, errors }. */
async function race(width) {
  const rt = await login();
  const out = await Promise.all(Array.from({ length: width }, (_, i) => refresh(nodes[i % nodes.length], rt)));
  const won = out.filter((o) => o.status === 200);
  let live = 0;
  for (const [i, w] of won.entries()) if ((await refresh(nodes[i % nodes.length], w.rt)).status === 200) live++;
  return { winners: won.length, live, errors: out.filter((o) => o.status !== 200).map((o) => `${o.status} ${o.error}`) };
}
await rebuild();
await registerMcpClient(kc, loadRecipe(new URL("../../../deploy/keycloak/adapter-recipe.json", import.meta.url).pathname), CLIENT, { redirect: "http://127.0.0.1:8765/callback", sidecarId: (await clientByName("victual-mcp")).id });
await login(); // stores the consent, so later logins do not race on it
const result = { mode, date: new Date().toISOString(), races: [] };
for (const width of [2, 8]) {
  const tally = { width, rounds, winners: {}, live: {}, errors: {} };
  let left = rounds;
  const started = Date.now();
  await Promise.all(Array.from({ length: 4 }, async () => {
    while (left-- > 0) {
      const r = await race(width);
      tally.winners[r.winners] = (tally.winners[r.winners] ?? 0) + 1;
      tally.live[r.live] = (tally.live[r.live] ?? 0) + 1;
      for (const e of r.errors) tally.errors[e] = (tally.errors[e] ?? 0) + 1;
    }
  }));
  tally.seconds = Math.round((Date.now() - started) / 1000);
  result.races.push(tally); console.log(JSON.stringify(tally));
}
// A client that lost the response to its refresh and retries with the token it still holds.
const rt0 = await login();
const first = await refresh(nodes[0], rt0), retry = await refresh(nodes.at(-1), rt0), after = await refresh(nodes[0], first.rt);
result.retry = { first: first.status, retry: `${retry.status} ${retry.error}`, newestAfterRetry: `${after.status} ${after.error ?? ""}`.trim() };
console.log(JSON.stringify(result.retry));
mkdirSync(new URL("results/", import.meta.url), { recursive: true });
writeFileSync(new URL(`results/concurrent-${mode}.json`, import.meta.url), JSON.stringify(result, null, 1) + "\n");
process.exit(0);
