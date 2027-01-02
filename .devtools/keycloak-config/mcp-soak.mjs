// Issue 86, MCP interface §11.5. Only run from kind-ci.sh on its disposable cluster.
// A kubectl port-forward to a Service would pin the entire run to one replica.
import assert from "node:assert/strict";
import { execFileSync } from "node:child_process";
import { createHash, randomBytes } from "node:crypto";
import { createRequire } from "node:module";
import { setTimeout as sleep } from "node:timers/promises";
import { ALL_READ_TOOLS } from "../../mcp/dist/config.js";
import { ALL_TOOLS } from "../../mcp/dist/tools/index.js";

const { Client, StreamableHTTPClientTransport } = createRequire(new URL("../../mcp/package.json", import.meta.url))("@modelcontextprotocol/client");
const reads = ["stock_overview", "expiring_soon", "missing_products", "find_product", "shopping_list", "recipes_i_can_cook"];
const rounds = 12;
let stage = "cluster setup";

async function connect(url, key, revision) {
  const mode = revision === "2025-11-25" ? "legacy" : { pin: revision };
  const client = new Client({ name: "victual-soak", version: "1" }, { versionNegotiation: { mode } });
  // A fresh connection for each request lets kube-proxy choose again.
  await client.connect(new StreamableHTTPClientTransport(url, {
    requestInit: { headers: { authorization: "Bearer " + key, connection: "close" } },
  }));
  assert.equal(client.getNegotiatedProtocolVersion(), revision);
  assert.equal(client.getServerVersion().name, "victual-mcp");
  return client;
}

async function listing(client, expected) {
  const { tools, cacheScope, ttlMs, _meta } = await client.listTools({}, { cacheMode: "refresh" });
  if (client.getNegotiatedProtocolVersion() === "2026-07-28") {
    assert.equal(cacheScope, "private");
    assert.equal(ttlMs, 300_000);
    assert.equal(_meta["io.modelcontextprotocol/serverInfo"].name, "victual-mcp");
  }
  assert.deepEqual(tools.map(tool => tool.name), expected);
  assert.ok(tools.every(tool => tool.annotations.readOnlyHint && tool.outputSchema));
}

async function call(client, name, denied = false) {
  const answer = await client.callTool({ name, arguments: name === "find_product" ? { query: "milk" } : {} });
  if (denied) {
    assert.equal(answer.isError, true);
    const error = JSON.parse(answer.content[1].text);
    assert.equal(error.error, "forbidden");
    assert.equal(error.victual_status, 403);
  } else {
    assert.ok(!answer.isError);
    ALL_TOOLS.find(tool => tool.name === name).outputSchema.parse(answer.structuredContent);
  }
}

async function soak(url, full, limited, revoke) {
  const pairs = [];
  try {
    for (const revision of ["2026-07-28", "2025-11-25"]) {
      stage = "negotiation " + revision;
      const admin = await connect(url, full, revision);
      const scoped = await connect(url, limited, revision);
      pairs.push([admin, scoped]);
      for (let i = 0; i < rounds; i++) {
        stage = "tool visibility " + revision;
        await Promise.all([listing(admin, ALL_READ_TOOLS), listing(scoped, ["list_locations"])]);
        const name = reads[i % reads.length];
        stage = name + " and scoped list_locations " + revision;
        await Promise.all([call(admin, name), call(scoped, "list_locations")]);
        stage = "stock_overview denial " + revision;
        await call(scoped, "stock_overview", true);
      }
      console.log(`pass  MCP ${revision}: ${rounds} rounds of filtered listings, reads and refusals`);
    }
    revoke();
    for (const [admin, scoped] of pairs) {
      stage = "permission removal";
      await listing(scoped, []);
      await call(scoped, "list_locations", true);
      await listing(admin, ALL_READ_TOOLS);
      await call(admin, "list_locations");
    }
    console.log("pass  MCP permission removal affected only the restricted key");
  } finally {
    await Promise.all(pairs.flat().map(client => client.close()));
  }
}

async function main() {
  const { GITHUB_RUN_ID, GITHUB_RUN_ATTEMPT, KIND_CLUSTER, KUBE_CONTEXT } = process.env;
  assert.ok(GITHUB_RUN_ID && GITHUB_RUN_ATTEMPT);
  assert.equal(KIND_CLUSTER, `gate-e-${GITHUB_RUN_ID}-${GITHUB_RUN_ATTEMPT}`);
  assert.equal(KUBE_CONTEXT, "kind-" + KIND_CLUSTER);
  const run = (bin, args, input) => execFileSync(bin, args, { input, encoding: "utf8", stdio: "pipe", timeout: 30_000 }).trim();
  assert.ok(run("kind", ["get", "clusters"]).split("\n").includes(KIND_CLUSTER));
  const kubectl = (args, input) => run("kubectl", ["--context", KUBE_CONTEXT, "-n", "victual", ...args], input);
  const sql = query => kubectl(["exec", "-i", "deploy/victual-postgres", "--",
    "psql", "-U", "postgres", "-d", "victual", "-v", "ON_ERROR_STOP=1", "-qAt"], query);
  const address = run("docker", ["inspect", "-f", "{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}", KIND_CLUSTER + "-control-plane"]);
  const service = kubectl(["patch", "service/victual-mcp", "-p", '{"spec":{"type":"NodePort"}}', "-o", "json"]);
  const full = randomBytes(25).toString("hex"), limited = randomBytes(25).toString("hex");
  const hash = key => createHash("sha256").update(key).digest("hex");
  try {
    const { spec } = JSON.parse(service);
    assert.equal(spec.sessionAffinity, "None");
    const pods = JSON.parse(kubectl(["get", "pods", "-l", "app.kubernetes.io/name=victual-mcp", "-o", "json"])).items;
    assert.equal(pods.length, 2);
    assert.ok(pods.every(pod => pod.status.conditions.some(c => c.type === "Ready" && c.status === "True")));
    const url = new URL(`http://${address}:${spec.ports[0].nodePort}/mcp`);
    stage = "service readiness";
    for (let i = 0; ; i++) {
      if (await fetch(new URL("/healthz", url), { signal: AbortSignal.timeout(1000) }).then(r => r.ok, () => false)) break;
      if (i === 29) throw new Error("MCP Service unavailable");
      await sleep(500);
    }

    // The same administrator presents two different MCP keys. Only their digests reach psql.
    stage = "temporary keys";
    sql(`INSERT INTO api_keys (api_key, user_id, expires, key_type, scoped)
      SELECT digest, (SELECT min(id) FROM users), now() + interval '10 minutes', 'mcp', scoped
      FROM (VALUES ('${hash(full)}', 0), ('${hash(limited)}', 1)) AS keys(digest, scoped);
      INSERT INTO api_key_permissions (api_key_id, permission_id)
      SELECT k.id, p.id FROM api_keys k CROSS JOIN permission_hierarchy p
      WHERE k.api_key = '${hash(limited)}' AND p.name = 'LOCATIONS_READ';`);
    await soak(url, full, limited, () => sql(`DELETE FROM api_key_permissions
      WHERE api_key_id = (SELECT id FROM api_keys WHERE api_key = '${hash(limited)}');`));

    // Only refusals produce a log entry. Count these on each pod without printing logs.
    stage = "backend distribution and credential privacy";
    const counts = pods.map(pod => {
      const log = kubectl(["logs", pod.metadata.name]);
      assert.ok(!log.includes(full) && !log.includes(limited));
      return (log.match(/tool stock_overview failed: Victual answered 403/g) ?? []).length;
    });
    assert.ok(counts.every(count => count > 0));
    assert.equal(counts[0] + counts[1], rounds * 2);
    console.log(`pass  MCP both replicas served refusals (${counts.join(" and ")}), neither logged a key`);
  } finally {
    sql(`DELETE FROM api_keys WHERE api_key IN ('${hash(full)}', '${hash(limited)}');`);
    kubectl(["patch", "service/victual-mcp", "-p", '{"spec":{"type":"ClusterIP"}}']);
  }
}

main().catch(() => {
  // SDK and kubectl messages can contain credentials.
  console.error("FAIL  MCP " + stage);
  process.exitCode = 1;
});
