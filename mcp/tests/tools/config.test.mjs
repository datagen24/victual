// §8: the OAuth settings are checked together at startup.
import { test, mock } from "node:test";
import assert from "node:assert/strict";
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
  const error = mock.method(console, "error", (line) => lines.push(String(line)));
  try {
    assert.throws(() => loadConfig({ ...base, ...env }), /exit 1/);
  } finally {
    exit.mock.restore();
    error.mock.restore();
  }
  return lines.join("\n");
}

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
