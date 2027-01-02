// ADR-0055 prerequisite 5: Claude Code against Keycloak through a stub registration adapter.
// Needs Keycloak on :8180 with override.json (./run.sh override). In this process:
//   :3000  the stub sidecar (RFC 9728 metadata, JWT checks, two tools) and the stub /register
//   :3999  a stub of the Anthropic Messages API that asks for one tool call, so the run needs no
//          model and no account
// Usage: node claude.mjs committed   the committed realm, the adapter using an administrator's credential
//        node claude.mjs proposed    the four bundles shown on the consent screen, and the adapter using
//                                    a create-client credential at Keycloak's registration endpoint
//        node claude.mjs recipe4     the committed realm and adapter from recipe 4 on (question 32), unchanged.
//                                    The two variants above need deploy/keycloak as it was at a7e86c9
// Claude Code runs with its own empty configuration directory under .work/.
import { consentForm } from "../../keycloak-config/consent.mjs";
import http from "node:http";
import { createPublicKey, randomBytes, verify } from "node:crypto";
import { mkdirSync, writeFileSync } from "node:fs";
import { spawn } from "node:child_process";
import { fileURLToPath } from "node:url";
import { ENV, ISSUER, KC, Jar, assertion, claims, kc, startSaIssuer, tokenCall } from "../../keycloak-config/lib.mjs";
import { loadRecipe, pickSlot, registerMcpClient } from "../../../deploy/keycloak/adapter.mjs";
import { PASSWORD, clientByName, limitAdapterToRegistration, rebuild, scopeByName } from "./common.mjs";

const variant = process.argv[2] ?? "committed";
const sa = startSaIssuer();
let slot = null;
const held = [];
const RS = "http://localhost:3000", MCP = ENV.VICTUAL_MCP_AUDIENCE, PRM = `${RS}/.well-known/oauth-protected-resource/mcp`;
const recipe = loadRecipe(new URL("../../../deploy/keycloak/adapter-recipe.json", import.meta.url).pathname);
const events = [], rows = [];
/** Records something a component saw, in order. */
const ev = (what, d = {}) => { events.push({ what, ...d }); if (process.env.VERBOSE) console.log("  .", what, JSON.stringify(d)); };
/** Records one case. */
function row(id, expected, observed, ok) { rows.push({ id, expected, observed, verdict: ok === null ? "obs" : ok ? "pass" : "FAIL" }); console.log(`${ok === null ? "obs " : ok ? "pass" : "FAIL"} ${id}: ${observed}`); }
const body = async (req) => { const c = []; for await (const x of req) c.push(x); return Buffer.concat(c).toString(); };

let keys = [];
/** Validates a bearer token as decision 3 requires; returns its claims or throws. */
async function validate(t) {
  const [h, p, s] = t.split("."), head = JSON.parse(Buffer.from(h, "base64url"));
  if (!keys.some((k) => k.kid === head.kid)) keys = (await (await fetch(`${ISSUER}/protocol/openid-connect/certs`)).json()).keys;
  const jwk = keys.find((k) => k.kid === head.kid);
  if (!jwk || head.alg !== "RS256" || !verify("RSA-SHA256", Buffer.from(`${h}.${p}`), createPublicKey({ key: jwk, format: "jwk" }), Buffer.from(s, "base64url"))) throw new Error("signature");
  const c = claims(t);
  if (c.iss !== ISSUER) throw new Error("iss");
  if (c.exp + 60 < Date.now() / 1000) throw new Error("exp");
  if (![].concat(c.aud ?? []).includes(MCP)) throw new Error(`aud ${JSON.stringify(c.aud)}`);
  return c;
}
const TOOLS = { list_stock: "victual:read", consume_stock: "victual:stock" };
http.createServer(async (req, res) => {
  const url = new URL(req.url, RS);
  const send = (st, b, h = {}) => { res.writeHead(st, { "Content-Type": "application/json", ...h }); res.end(b === undefined ? "" : JSON.stringify(b)); };
  if (url.pathname.startsWith("/.well-known/oauth-protected-resource")) { ev("prm"); return send(200, { resource: MCP, authorization_servers: [ISSUER], scopes_supported: ["victual:read"], bearer_methods_supported: ["header"] }); }
  if (url.pathname === "/register" && req.method === "POST") {
    const m = JSON.parse(await body(req));
    ev("register", { redirect_uris: m.redirect_uris, auth: m.token_endpoint_auth_method, grants: m.grant_types, scope: m.scope });
    const ok = (m.redirect_uris ?? []).length === 1 && /^(https:\/\/|http:\/\/(localhost|127\.0\.0\.1)(:\d+)?\/)/.test(m.redirect_uris[0]) && (m.token_endpoint_auth_method ?? "none") === "none";
    if (!ok) return send(400, { error: "invalid_client_metadata" });
    const id = `mcp-${randomBytes(6).toString("hex")}`;
    if (variant === "recipe4") {
      const t = await tokenCall({ grant_type: "client_credentials", client_id: "victual-registration-adapter", ...assertion(sa.mint("system:serviceaccount:victual:victual")) });
      await registerMcpClient(ISSUER, t.body.access_token, recipe, { clientId: id, redirectUris: m.redirect_uris, slot: pickSlot(recipe, held) });
      held.push({ slot: pickSlot(recipe, held), freedAt: null });
    } else if (variant === "committed") await registerMcpClient(kc, recipe, id, { redirect: m.redirect_uris[0], sidecarId: (await clientByName("victual-mcp")).id });
    else {
      const t = await tokenCall({ grant_type: "client_credentials", client_id: "victual-registration-adapter", ...assertion(sa.mint("system:serviceaccount:victual:victual")) });
      const v = recipe.versions[recipe.version];
      const r = await fetch(`${ISSUER}/clients-registrations/default`, { method: "POST", headers: { Authorization: `Bearer ${t.body.access_token}`, "Content-Type": "application/json" },
        body: JSON.stringify({ clientId: id, publicClient: true, redirectUris: m.redirect_uris, defaultClientScopes: [...v.defaultScopes, slot], optionalClientScopes: v.optionalScopes }) });
      ev("limited-credential", { status: r.status });
      if (r.status !== 201) return send(400, { error: "invalid_client_metadata" });
    }
    return send(201, { client_id: id, client_id_issued_at: Math.floor(Date.now() / 1000), client_name: m.client_name, redirect_uris: m.redirect_uris, grant_types: ["authorization_code", "refresh_token"], response_types: ["code"], token_endpoint_auth_method: "none" });
  }
  if (url.pathname !== "/mcp") { ev("other", { path: url.pathname }); return send(404, {}); }
  const bearer = /^Bearer (.+)$/i.exec(req.headers.authorization ?? "")?.[1];
  if (!bearer) { ev("401"); return send(401, {}, { "WWW-Authenticate": `Bearer resource_metadata="${PRM}", scope="victual:read"` }); }
  let c;
  try { c = await validate(bearer); } catch (e) { ev("rejected", { why: e.message }); return send(401, {}, { "WWW-Authenticate": `Bearer resource_metadata="${PRM}", error="invalid_token"` }); }
  if (req.method !== "POST") return send(405, {});
  const m = JSON.parse(await body(req)), scopes = (c.scope ?? "").split(" ");
  ev("mcp", { method: m.method, tool: m.params?.name, scope: c.scope });
  if (m.id === undefined) return send(202);
  const reply = (result) => send(200, { jsonrpc: "2.0", id: m.id, result });
  if (m.method === "initialize") return reply({ protocolVersion: m.params.protocolVersion, capabilities: { tools: {} }, serverInfo: { name: "stub-sidecar", version: "0" } });
  if (m.method === "tools/list") return reply({ tools: Object.keys(TOOLS).map((name) => ({ name, description: name, inputSchema: { type: "object", properties: {} } })) });
  if (m.method === "tools/call") {
    const need = TOOLS[m.params.name];
    if (!scopes.includes(need)) { ev("403", { need }); return send(403, { error: "insufficient_scope" }, { "WWW-Authenticate": `Bearer error="insufficient_scope", scope="victual:read ${need}", resource_metadata="${PRM}"` }); }
    ev("called", { tool: m.params.name });
    return reply({ content: [{ type: "text", text: `${m.params.name} done` }] });
  }
  return send(200, { jsonrpc: "2.0", id: m.id, error: { code: -32601, message: "method not found" } });
}).listen(3000, "localhost");

let wanted = "list_stock";
const seen = [];
http.createServer(async (req, res) => {
  const raw = await body(req);
  if (!req.url.startsWith("/v1/messages") || req.url.includes("count_tokens")) { res.writeHead(200, { "Content-Type": "application/json" }); return res.end(req.url.includes("count_tokens") ? '{"input_tokens":1}' : "{}"); }
  const m = JSON.parse(raw), tool = (m.tools ?? []).map((t) => t.name).find((n) => n.endsWith(`__${wanted}`));
  const results = m.messages.flatMap((x) => (Array.isArray(x.content) ? x.content : [])).filter((x) => x.type === "tool_result");
  if (m.tools?.length) seen.push({ tool: !!tool, results: results.map((r) => JSON.stringify(r.content).slice(0, 300)) });
  const use = tool && !results.length;
  const block = use ? { type: "tool_use", id: `toolu_${randomBytes(8).toString("hex")}`, name: tool, input: {} } : { type: "text", text: "finished" };
  const msg = { id: `msg_${randomBytes(6).toString("hex")}`, type: "message", role: "assistant", model: m.model, content: [], stop_reason: null, stop_sequence: null, usage: { input_tokens: 1, output_tokens: 1 } };
  if (!m.stream) { res.writeHead(200, { "Content-Type": "application/json" }); return res.end(JSON.stringify({ ...msg, content: [block], stop_reason: use ? "tool_use" : "end_turn" })); }
  res.writeHead(200, { "Content-Type": "text/event-stream" });
  const e = (type, d) => res.write(`event: ${type}\ndata: ${JSON.stringify({ type, ...d })}\n\n`);
  e("message_start", { message: msg });
  e("content_block_start", { index: 0, content_block: use ? { ...block, input: {} } : { type: "text", text: "" } });
  e("content_block_delta", { index: 0, delta: use ? { type: "input_json_delta", partial_json: "{}" } : { type: "text_delta", text: "finished" } });
  e("content_block_stop", { index: 0 });
  e("message_delta", { delta: { stop_reason: use ? "tool_use" : "end_turn", stop_sequence: null }, usage: { output_tokens: 1 } });
  e("message_stop", {}); res.end();
}).listen(3999, "127.0.0.1");

const work = fileURLToPath(new URL(`.work/${Date.now()}/`, import.meta.url));
mkdirSync(`${work}home`, { recursive: true }); mkdirSync(`${work}project`);
const env = { PATH: process.env.PATH, HOME: `${work}home`, CLAUDE_CONFIG_DIR: `${work}home/.claude`, ANTHROPIC_BASE_URL: "http://127.0.0.1:3999", ANTHROPIC_API_KEY: "stub", CLAUDE_CODE_DISABLE_NONESSENTIAL_TRAFFIC: "1", DISABLE_AUTOUPDATER: "1", TERM: "xterm", ENABLE_TOOL_SEARCH: "false" };
/** Runs claude with `args`; `onOut` sees the accumulated output and may write to stdin. */
function claude(args, onOut, limit = 45_000) {
  // The login command refuses to run without a terminal, so script(1) gives it one, wide enough
  // that the authorization URL is not wrapped.
  const [cmd, argv] = onOut ? ["script", ["-qfec", `stty cols 4000; claude ${args.join(" ")}`, "/dev/null"]] : ["claude", args];
  return new Promise((res) => {
    const p = spawn(cmd, argv, { cwd: `${work}project`, env, stdio: [onOut ? "pipe" : "ignore", "pipe", "pipe"] });
    let out = "";
    const timer = setTimeout(() => { out += "\n[timed out]"; p.kill(); }, limit);
    for (const s of [p.stdout, p.stderr]) s.on("data", (d) => { out += d; onOut?.(out, p); });
    p.on("close", (code) => { clearTimeout(timer); res({ code, out }); });
  });
}
const unhtml = (s) => s.replace(/&amp;/g, "&").replace(/&#x3D;/g, "=").replace(/&#39;/g, "'").replace(/&quot;/g, '"');
const browser = new Jar();
/** Plays the person: opens the authorization URL, logs in, accepts consent; returns the callback URL. */
async function person(start) {
  const redirect = new URL(start).searchParams.get("redirect_uri");
  let url = start, init = {}, consent = null;
  for (let i = 0; i < 25; i++) {
    const r = await fetch(url, { ...init, redirect: "manual", headers: { ...(init.headers ?? {}), Cookie: browser.header(url) } });
    browser.take(r); init = {};
    if (r.status >= 300 && r.status < 400) { url = new URL(r.headers.get("location"), url).toString(); if (url.startsWith(redirect)) return { url, consent }; continue; }
    const html = await r.text();
    const f = /<form[^>]*id="kc-form-login"[^>]*action="([^"]+)"/.exec(html);
    const grant = f ? null : consentForm(html, KC);
    if (!f && !grant) throw new Error(`stopped at ${r.status} ${html.replace(/<[^>]+>/g, " ").replace(/\s+/g, " ").slice(0, 300)}`);
    if (grant) consent = [...html.matchAll(/<span>([^<]*)<\/span>/g)].map((x) => x[1].trim()).filter(Boolean);
    url = grant ? grant.action : new URL(unhtml(f[1]), KC).toString();
    init = { method: "POST", body: grant ? grant.body : new URLSearchParams({ username: "alice", password: PASSWORD }), headers: { "Content-Type": "application/x-www-form-urlencoded" } };
  }
  throw new Error("too many steps");
}
/** `claude mcp login`, with the person approving in the browser and pasting the callback URL. */
async function login() {
  let started = false, req = null, problem = null, consent = null;
  const r = await claude(["mcp", "login", "--no-browser", "victual"], async (out, p) => {
    const u = /https?:\/\/localhost:8180\/[^\s\x07\x1b]+(?=[\s\x07\x1b])/.exec(out);
    if (!u || started || !/state=[^&\s]+/.test(u[0])) return;
    started = true; req = Object.fromEntries(new URL(u[0]).searchParams);
    try { const cb = await person(u[0]); consent = cb.consent; if (new URL(cb.url).searchParams.get("error")) problem = cb.url; p.stdin.write(`${cb.url}\r`); } catch (e) { problem = e.message; p.kill(); }
  });
  return { ...r, req, problem, consent };
}
/** One non-interactive prompt whose stub model asks for `tool`. */
async function prompt(tool) { wanted = tool; seen.length = 0; const n = events.length; const r = await claude(["-p", `call ${tool}`, "--allowedTools", "mcp__victual__list_stock,mcp__victual__consume_stock"]); return { ...r, ev: events.slice(n) }; }

try {
  await rebuild();
  if (variant === "proposed") {
    for (const [n, text] of Object.entries({ "victual:read": "Read your household data", "victual:shopping": "Change shopping lists", "victual:stock": "Book stock changes", "victual:catalog": "Create and edit products" })) {
      const sc = await scopeByName(n);
      await kc.call("PUT", `/client-scopes/${sc.id}`, { ...sc, attributes: { ...sc.attributes, "display.on.consent.screen": "true", "consent.screen.text": text } });
    }
    slot = await limitAdapterToRegistration("slot-1");
  }
  for (const d of ["openid-configuration", "oauth-authorization-server"]) {
    const m = await (await fetch(`${ISSUER}/.well-known/${d}`)).json();
    row(`M-${d}`, "discovery names the stub adapter's registration endpoint; the issuer is unchanged", `registration_endpoint=${m.registration_endpoint} issuer=${m.issuer}`, m.registration_endpoint === `${RS}/register` && m.issuer === ISSUER);
  }
  const master = await (await fetch(`${KC}/realms/master/.well-known/openid-configuration`)).json();
  row("M-master", "observation: the override in another realm of the same server", `registration_endpoint=${master.registration_endpoint}`, null);
  const v = await claude(["--version"]); row("C0", "observation: client", v.out.trim(), null);
  await claude(["mcp", "add", "--transport", "http", "--scope", "user", "victual", MCP]);
  const a = await login(), reg = events.find((e) => e.what === "register");
  row("C1", "Claude Code finds the endpoint from Keycloak's metadata and registers", JSON.stringify(reg ?? null), !!reg);
  row("C2", "the first authorization requests the read scope only", `scope="${a.req?.scope}" resource=${a.req?.resource} pkce=${a.req?.code_challenge_method}`, /victual:read/.test(a.req?.scope ?? "") && !/victual:(stock|shopping|catalog)/.test(a.req?.scope ?? ""));
  row("C3", "login completes", `exit ${a.code} ${a.problem ?? ""} ${a.out.trim().split("\n").at(-1)}; `, a.code === 0 && !a.problem);
  row("C3c", "the consent screen names the read permission", JSON.stringify(a.consent), !!a.consent?.some((x) => /victual:read|Read your household|View the household/.test(x)));
  const b = await prompt("list_stock");
  row("C4", "a read tool call completes with a read-only token", `${JSON.stringify(b.ev.filter((e) => e.tool))}; exit ${b.code}`, b.ev.some((e) => e.what === "called" && e.tool === "list_stock"));
  const c = await prompt("consume_stock");
  row("C5", "the write tool is refused with 403 insufficient_scope", JSON.stringify(c.ev.filter((e) => e.what === "403")), c.ev.some((e) => e.what === "403"));
  row("C5o", "observation: what the model was told", JSON.stringify(seen.at(-1)), null);
  const e = await login();
  row("C6", "authenticating again asks for the write scope", `scope="${e.req?.scope}" client ${e.req?.client_id === a.req?.client_id ? "same" : "different"}; exit ${e.code} ${e.problem ?? ""}`, /victual:stock/.test(e.req?.scope ?? "") && e.code === 0);
  row("C6c", "the person is asked before the write scope is granted", `consent screen: ${JSON.stringify(e.consent)}`, !!e.consent?.some((x) => /victual:stock|Book stock|Record stock/.test(x)));
  const f = await prompt("consume_stock");
  row("C7", "the write tool call completes", JSON.stringify(f.ev.filter((x) => x.tool)), f.ev.some((x) => x.what === "called" && x.tool === "consume_stock"));
  if (process.env.VERBOSE) console.log(a.out, "\n----\n", c.out, "\n----\n", e.out);
} catch (e) { row("ERR", "runs", e.stack, false); }
mkdirSync(new URL("results/", import.meta.url), { recursive: true });
writeFileSync(new URL(`results/claude-${variant}.json`, import.meta.url), JSON.stringify(rows, null, 1) + "\n");
process.exit(0);
