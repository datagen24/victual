// Spec §11.1. Plan 14 records statuses and JSON shapes, without household values.
// Materialize one example per recorded row, choosing related ids for the joins.
// Only keys in the snapshot enter the response, so a missing field stays missing.
import assert from "node:assert/strict";
import { readFile } from "node:fs/promises";
import { test } from "node:test";
import { ALL_TOOLS } from "../../dist/tools/index.js";
import { VictualClient } from "../../dist/victual/client.js";

function example(shape, path, field) {
  if (Array.isArray(shape)) return shape.map((row) => example(row, path));
  if (shape.__empty_list__) return [];
  if (typeof shape === "object") {
    return Object.fromEntries(Object.entries(shape).map(([key, value]) => [key, example(value, path, key)]));
  }

  // Use a populated value for a union such as integer|null.
  switch (shape.split("|").find((type) => type !== "null") ?? "null") {
    case "null": return null;
    case "string(date)": return "2026-10-05";
    case "string(date-time)": return "2026-10-03 12:00:00";
    case "string":
      if (field === "type") return "normal";
      if (field !== "name") return "text";
      if (path === "/api/objects/quantity_units") return "Piece";
      if (path === "/api/objects/recipes") return "Toast";
      return "Bread";
    case "boolean": return true;
    case "number": return 2.5;
    case "integer":
      if (field === "id") {
        if (path === "/api/objects/quantity_units") return 7;
        if (path === "/api/objects/recipes") return 11;
        if (path === "/api/objects/shopping_list") return 23;
        return 3;
      }
      return {
        product_id: 3, product_group_id: 5, qu_id_stock: 7, qu_id: 7, recipe_id: 11,
        amount: 4, amount_missing: 2, missing_products_count: 0,
      }[field] ?? 1;
    default: assert.fail(`Unknown shape for ${path}.${field}: ${shape}`);
  }
}

const due = { product_id: 3, name: "Bread", amount: 4, unit: "Piece", due_date: "2026-10-05" };
const reads = {
  stock_overview: { total: 1, rows: [{ ...due, amount_opened: 1, product_group_id: 5 }] },
  expiring_soon: { due: [due], overdue: [], expired: [] },
  missing_products: { total: 1, rows: [{ product_id: 3, name: "Bread", amount_missing: 2, is_partly_in_stock: true }] },
  find_product: { rows: [{ product_id: 3, name: "Bread", product_group_id: 5, unit: "Piece", in_stock_amount: 4 }] },
  shopping_list: {
    total: 1, rows: [{ item_id: 23, product_id: 3, name: "Bread", amount: 4, unit: "Piece", done: true, note: null }],
  },
  recipes_i_can_cook: {
    can_cook: [{ recipe_id: 11, name: "Toast", missing_products_count: 0 }], missing_little: [],
  },
};

for (const identity of ["admin", "restricted"]) {
  const file = new URL(`../../../tests/Pgsql/snapshots/contract-${identity}.json`, import.meta.url);
  const snapshot = JSON.parse(await readFile(file, "utf8"));
  for (const [name, expected] of Object.entries(reads)) {
    test(`${name} consumes the ${identity} REST contract`, async (t) => {
      const client = new VictualClient({ VICTUAL_BASE_URL: "http://victual.invalid", MCP_REQUEST_TIMEOUT_MS: 1000 });
      const credential = { headers: { "VICTUAL-API-KEY": identity } };
      t.mock.method(globalThis, "fetch", async (url, init) => {
        const route = url.pathname.replace(/^\/api\/objects\/([^/]+)$/, "/api/objects/{entity} ($1)");
        const operation = `${init.method} ${route}`;
        const response = snapshot[operation];
        assert.ok(response, `No recorded response for ${operation}`);
        return Response.json(example(response.shape, url.pathname), { status: response.status });
      });

      const tool = ALL_TOOLS.find((tool) => tool.name === name);
      const input = tool.inputSchema.parse(name === "find_product" ? { query: "bread" } : {});
      const { data } = await tool.handler(input, { client, credential });
      tool.outputSchema.parse(data);
      // Compare the unparsed result too. Schema parsing can strip extra fields such as prices.
      assert.deepEqual(data, expected);
    });
  }
}
