// Runs server.test.mjs again with an issuer configured; see the comment at its top.
process.env.TEST_WITH_ISSUER = "1";
await import("./server.test.mjs");
