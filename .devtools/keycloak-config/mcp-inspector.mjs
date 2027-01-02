// MCP interface §11.2–3. The Live Keycloak application job supplies a throwaway
// database, its sidecar and the Inspector CLI. No bearer belongs in argv or the log.
import assert from "node:assert/strict";
import { execFile } from "node:child_process";
import { createHash, randomBytes } from "node:crypto";
import { mkdtempSync, rmSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { join } from "node:path";
import { promisify } from "node:util";
import { ALL_READ_TOOLS } from "../../mcp/dist/config.js";
import { ALL_TOOLS } from "../../mcp/dist/tools/index.js";

export async function inspect({ url, psql, userId, apiKey, rpc, call }) {
  const work = mkdtempSync(join(tmpdir(), "victual-inspector-"));
  const config = join(work, "config.json");
  const run = randomBytes(5).toString("hex");
  const keyFor = (id) => {
    const key = randomBytes(25).toString("hex");
    const hash = createHash("sha256").update(key).digest("hex");
    psql(`INSERT INTO api_keys (api_key, user_id, expires, key_type, read_only)
      VALUES ('${hash}', ${id}, now() + interval '10 minutes', 'mcp', 1)`);
    return key;
  };
  const invoke = async (...args) => {
    const { stdout } = await promisify(execFile)(process.env.INSPECTOR_CLI,
      ["--cli", "--config", config, "--server", "victual", "--method", ...args],
      { timeout: 30_000, env: { PATH: process.env.PATH, HOME: work } });
    return JSON.parse(stdout);
  };
  const list = async key => {
    const reply = await rpc("tools/list", {}, { authorization: "Bearer " + key });
    assert.equal(reply.status, 200);
    return reply.result.tools.map(tool => tool.name);
  };
  const refused = (reply, category, status) => {
    assert.equal(reply.result?.isError, true);
    const detail = JSON.parse(reply.result.content[1].text);
    assert.equal(detail.error, category);
    assert.equal(detail.victual_status, status);
  };
  try {
    const key = keyFor(userId);
    writeFileSync(config, JSON.stringify({ mcpServers: {
      victual: { type: "http", url, headers: { Authorization: "Bearer " + key } },
    } }), { mode: 0o600 });
    const { tools } = await invoke("tools/list");
    assert.deepEqual(tools.map(tool => tool.name), ALL_READ_TOOLS);
    for (const name of ["stock_overview", "expiring_soon", "missing_products", "find_product", "shopping_list", "recipes_i_can_cook"]) {
      const args = name === "find_product" ? ["--tool-arg", "query=Rice"] : [];
      const answer = await invoke("tools/call", "--tool-name", name, ...args);
      assert.ok(!answer.isError, name);
      ALL_TOOLS.find(tool => tool.name === name).outputSchema.parse(answer.structuredContent);
    }

    assert.equal((await rpc("tools/list", {}, {})).status, 401);
    assert.equal((await rpc("tools/list", {}, { authorization: "Bearer " + apiKey })).status, 401);
    refused(await call(randomBytes(25).toString("hex"), "stock_overview"), "unauthorized", 401);
    refused(await call(key, "create_location", { name: "Refused " + run }), "forbidden", 403);
    assert.equal(psql(`SELECT count(*) FROM locations WHERE name = 'Refused ${run}'`), "0");

    // Two people differ in a single leaf. A fresh listing and a direct call
    // must agree immediately after removing that leaf from the first person.
    const people = ["cook", "reader"].map(role => psql(
      `INSERT INTO users (username, password) VALUES ('${role}-${run}', 'x') RETURNING id`));
    psql(`INSERT INTO user_permissions (user_id, permission_id)
      SELECT person, p.id FROM unnest(ARRAY[${people}]) person CROSS JOIN permission_hierarchy p
      WHERE p.name IN ('LOCATIONS_READ','RECIPE_INGREDIENTS_READ','RECIPE_NESTINGS_READ')
        OR (person = ${people[0]} AND p.name = 'RECIPES_READ')`);
    const [cook, reader] = people.map(keyFor);
    assert.deepEqual(await list(cook), ["recipes_i_can_cook", "list_locations"]);
    assert.deepEqual(await list(reader), ["list_locations"]);
    assert.ok((await call(cook, "recipes_i_can_cook")).result?.structuredContent);
    psql(`DELETE FROM user_permissions WHERE user_id = ${people[0]} AND
      permission_id = (SELECT id FROM permission_hierarchy WHERE name = 'RECIPES_READ')`);
    assert.deepEqual(await list(cook), ["list_locations"]);
    refused(await call(cook, "recipes_i_can_cook"), "forbidden", 403);
    assert.ok((await call(cook, "list_locations")).result?.structuredContent);
  } finally {
    rmSync(work, { recursive: true, force: true });
  }
}
