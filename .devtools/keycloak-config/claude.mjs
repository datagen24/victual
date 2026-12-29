// Runs the real Claude Code, for sidecar.mjs. It gets an empty configuration directory of its own
// and a stub of the Anthropic Messages API that asks for one tool call, so it needs no model and
// no account.
import { spawn } from "node:child_process";
import { randomBytes } from "node:crypto";
import { mkdirSync } from "node:fs";
import { createServer } from "node:http";
import { join } from "node:path";
import { answerPages } from "./lib.mjs";

const MODEL_PORT = 3999;

/** Claude Code with one MCP server, `victual`, at `url`. `steps` is what the person types to sign in. */
export async function startClaude({ url, directory, steps }) {
  let wanted = { tool: "", input: {} };
  const results = [];
  const model = createServer(async (req, res) => {
    const chunks = [];
    for await (const chunk of req) chunks.push(chunk);
    const json = (body) => { res.writeHead(200, { "content-type": "application/json" }); res.end(JSON.stringify(body)); };
    if (!req.url.startsWith("/v1/messages") || req.url.includes("count_tokens")) return json({ input_tokens: 1 });
    const request = JSON.parse(Buffer.concat(chunks));
    const name = (request.tools ?? []).map((t) => t.name).find((n) => n.endsWith(`__${wanted.tool}`));
    const answered = request.messages.flatMap((m) => (Array.isArray(m.content) ? m.content : [])).filter((c) => c.type === "tool_result");
    results.push(...answered.map((r) => JSON.stringify(r.content)));
    const use = name && !answered.length;
    const block = use ? { type: "tool_use", id: `toolu_${randomBytes(8).toString("hex")}`, name, input: wanted.input } : { type: "text", text: "finished" };
    const message = { id: `msg_${randomBytes(6).toString("hex")}`, type: "message", role: "assistant", model: request.model, content: [], stop_reason: null, stop_sequence: null, usage: { input_tokens: 1, output_tokens: 1 } };
    const stop = use ? "tool_use" : "end_turn";
    if (!request.stream) return json({ ...message, content: [block], stop_reason: stop });
    res.writeHead(200, { "content-type": "text/event-stream" });
    const send = (type, data) => res.write(`event: ${type}\ndata: ${JSON.stringify({ type, ...data })}\n\n`);
    send("message_start", { message });
    send("content_block_start", { index: 0, content_block: use ? { ...block, input: {} } : { type: "text", text: "" } });
    send("content_block_delta", { index: 0, delta: use ? { type: "input_json_delta", partial_json: JSON.stringify(block.input) } : { type: "text_delta", text: block.text } });
    send("content_block_stop", { index: 0 });
    send("message_delta", { delta: { stop_reason: stop, stop_sequence: null }, usage: { output_tokens: 1 } });
    send("message_stop", {});
    res.end();
  }).listen(MODEL_PORT, "127.0.0.1");

  const home = join(directory, "home"), project = join(directory, "project");
  mkdirSync(home); mkdirSync(project);
  const env = {
    PATH: process.env.PATH, HOME: home, CLAUDE_CONFIG_DIR: join(home, ".claude"), TERM: "xterm", ENABLE_TOOL_SEARCH: "false",
    ANTHROPIC_BASE_URL: `http://127.0.0.1:${MODEL_PORT}`, ANTHROPIC_API_KEY: "stub", CLAUDE_CODE_DISABLE_NONESSENTIAL_TRAFFIC: "1", DISABLE_AUTOUPDATER: "1",
  };
  /** Runs one command. `onOutput` sees the output so far and may write to it. */
  const run = (args, onOutput) => new Promise((resolve) => {
    // `mcp login` refuses to run without a terminal, so script(1) gives it one, wide enough that
    // the address is not wrapped
    const [command, argv] = onOutput ? ["script", ["-qfec", `stty cols 4000; claude ${args.join(" ")}`, "/dev/null"]] : ["claude", args];
    const child = spawn(command, argv, { cwd: project, env, stdio: [onOutput ? "pipe" : "ignore", "pipe", "pipe"] });
    let output = "";
    const timer = setTimeout(() => { output += "\n[timed out]"; child.kill(); }, 30_000);
    for (const stream of [child.stdout, child.stderr]) stream.on("data", (chunk) => { output += chunk; onOutput?.(output, child); });
    child.on("close", (code) => { clearTimeout(timer); resolve({ code, output }); });
  });

  const version = (await run(["--version"])).output.trim();
  await run(["mcp", "add", "--transport", "http", "--scope", "user", "victual", url]);

  return {
    version,
    /** Signs in, as the person does who opens the address and pastes the one they end up at. */
    async login() {
      let request = null, consent = null, problem = null;
      const { code, output } = await run(["mcp", "login", "--no-browser", "victual"], async (text, child) => {
        const address = /https?:\/\/localhost:8180\/[^\s\x07\x1b]*state=[^\s\x07\x1b]+(?=[\s\x07\x1b])/.exec(text)?.[0];
        if (!address || request) return;
        request = Object.fromEntries(new URL(address).searchParams);
        try {
          const page = await answerPages(address, request.redirect_uri, steps);
          consent = page.consent;
          child.stdin.write(`${page.redirect}\r`);
        } catch (error) { problem = error.message; child.kill(); }
      });
      return { ok: code === 0 && !problem, request, consent, problem: problem ?? output.replace(/\x1b\[[0-9;]*m/g, "").slice(-400).replace(/\s+/g, " ") };
    },
    /** Has the model call `tool`; returns what Claude Code gave it back. */
    async call(tool, input = {}) {
      wanted = { tool, input };
      results.length = 0;
      await run(["-p", `call ${tool}`, "--allowedTools", `mcp__victual__${tool}`]);
      return results.at(-1) ?? "";
    },
    /** Forgets the saved login and registration. */
    logout: () => run(["mcp", "logout", "victual"]),
    close: () => model.close(),
  };
}
