#!/usr/bin/env node
import { loadConfig } from "./config.js";
import { buildServer } from "./server.js";

const config = loadConfig();
const server = buildServer(config);
// Node includes the bind address in the error text.
function bindFailed(): never {
  console.error("victual-mcp: cannot listen on MCP_PORT");
  process.exit(1);
}
server.httpServer.once("error", bindFailed);
await server.listen();
server.httpServer.off("error", bindFailed);

console.log("victual-mcp: listening");

// SIGTERM is what Kubernetes sends; there is no state to flush, only in-flight requests.
for (const signal of ["SIGTERM", "SIGINT"] as const) {
  process.once(signal, () => {
    void server.close().finally(() => process.exit(0));
  });
}
