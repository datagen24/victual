// §8: the OAuth settings are checked together at startup.
import { test, mock } from "node:test";
import assert from "node:assert/strict";
import { spawnSync } from "node:child_process";
import { format } from "node:util";
import { loadConfig } from "../../dist/config.js";

const base = { VICTUAL_BASE_URL: "http://victual:8080" };
const settings = {
  OAUTH_ISSUER: "https://id.example.com/realms/victual",
  OAUTH_MCP_AUDIENCE: "https://mcp.example.com/mcp",
  OAUTH_API_AUDIENCE: "https://victual.example.com/api",
  OAUTH_ASSERTION_FILE: "/var/run/secrets/keycloak/token",
};

/** What startup prints when it refuses `env`. */
function refusal(env) {
  const lines = [];
  const exit = mock.method(process, "exit", (code) => {
    throw new Error(`exit ${code}`);
  });
  const error = mock.method(console, "error", (...args) => lines.push(format(...args)));
  try {
    assert.throws(() => loadConfig({ ...base, ...env }), /exit 1/);
  } finally {
    exit.mock.restore();
    error.mock.restore();
  }
  return lines.join("\n");
}

test("invalid settings are named without printing their values", () => {
  const printed = refusal({ VICTUAL_BASE_URL: "invalid-secret", LOG_LEVEL: "secret-level", MCP_PORT: "76543" });
  for (const name of ["VICTUAL_BASE_URL", "LOG_LEVEL", "MCP_PORT"]) assert.ok(printed.includes(name), printed);
  assert.doesNotMatch(printed, /secret|76543/);
});

test("unknown tools, including inherited names, produce a single safe error", () => {
  for (const entry of ["secret-tool\nextra line,second-secret", "constructor", "__proto__"]) {
    assert.equal(refusal({ MCP_ENABLED_TOOLS: `all-read,${entry}` }), "victual-mcp: unknown MCP_ENABLED_TOOLS entry");
  }
});

// Exercise the entry point with its own environment and signal handlers, without binding a port.
function startup(fail) {
  return spawnSync(process.execPath, ["--input-type=module"], {
    cwd: new URL("../../", import.meta.url),
    encoding: "utf8",
    env: { VICTUAL_BASE_URL: "https://user:secret@victual.invalid/private?token=example", MCP_PORT: "43210", FAIL: String(fail) },
    timeout: 10000,
    input: `
      import { Server } from "node:http";
      Server.prototype.listen = function ({ port }, ready) {
        if (process.env.FAIL === "true") this.emit("error", new Error("address in use: " + port));
        else ready();
        return this;
      };
      await import("./dist/main.js");
    `,
  });
}

test("startup logs omit the Victual URL, credentials and port", () => {
  const result = startup(false);
  assert.equal(result.status, 0, result.stderr);
  assert.equal(result.stdout.trim(), "victual-mcp: listening");
  assert.equal(result.stderr, "");
});

test("a bind failure exits without printing the address", () => {
  const result = startup(true);
  assert.equal(result.status, 1);
  assert.equal(result.stdout, "");
  assert.equal(result.stderr.trim(), "victual-mcp: cannot listen on MCP_PORT");
});

test("OAuth is off without its settings, and an empty value is an unset one", () => {
  assert.equal(loadConfig(base).oauth, undefined);
  assert.equal(loadConfig({ ...base, OAUTH_ISSUER: "", OAUTH_DISCOVERY_URL: "" }).oauth, undefined);
});

test("the discovery address comes from the issuer unless it is set", () => {
  assert.deepEqual(loadConfig({ ...base, ...settings }).oauth, {
    issuer: "https://id.example.com/realms/victual",
    mcpAudience: "https://mcp.example.com/mcp",
    apiAudience: "https://victual.example.com/api",
    discoveryUrl: "https://id.example.com/realms/victual/.well-known/openid-configuration",
    assertionFile: "/var/run/secrets/keycloak/token",
  });
  const inside = "http://keycloak:8080/realms/victual/.well-known/openid-configuration";
  assert.equal(loadConfig({ ...base, ...settings, OAUTH_DISCOVERY_URL: inside }).oauth.discoveryUrl, inside);
});

test("an incomplete or wrong OAuth setting stops the start and is named", () => {
  assert.match(refusal({ OAUTH_MCP_AUDIENCE: settings.OAUTH_MCP_AUDIENCE }), /OAUTH_MCP_AUDIENCE without OAUTH_ISSUER/);
  for (const name of ["OAUTH_MCP_AUDIENCE", "OAUTH_API_AUDIENCE", "OAUTH_ASSERTION_FILE"]) {
    assert.ok(refusal({ ...settings, [name]: "" }).includes(name));
  }
  for (const [name, value] of [
    ["OAUTH_ISSUER", "http://id.example.com/realms/victual"],
    ["OAUTH_ISSUER", "https://user:secret@id.example.com/"],
    ["OAUTH_ISSUER", 'https://id.example.com/"x'],
    ["OAUTH_MCP_AUDIENCE", "https://mcp.example.com/"],
    ["OAUTH_API_AUDIENCE", "https://victual.example.com"],
    ["OAUTH_DISCOVERY_URL", "file:///etc/passwd"],
    ["OAUTH_ASSERTION_FILE", "token"],
  ]) {
    const printed = refusal({ ...settings, [name]: value });
    assert.ok(printed.includes(`${name}: has to`), printed);
    assert.ok(!printed.includes(value), "a refused value is not printed");
  }
});
