// Compares results.json, which probe.mjs writes, with the recorded verdicts of the core run.
//   node verdicts.mjs            exit 1 if a verdict differs, or a case is missing or new
//   node verdicts.mjs --write    record results.json's verdicts as the expected ones
// CI runs it after the probe (.github/workflows/nix.yml), because a FAIL in the probe is a finding
// about Keycloak that README.md explains, not a broken build.
import { readFileSync, writeFileSync } from "node:fs";

const file = new URL("./verdicts.json", import.meta.url);
const { mode, results } = JSON.parse(readFileSync(new URL("./results.json", import.meta.url)));
const got = Object.fromEntries(results.map((r) => [r.id, r.verdict]));
if (process.argv.includes("--write")) {
  writeFileSync(file, `${JSON.stringify(got, null, 1)}\n`);
} else {
  const expected = JSON.parse(readFileSync(file));
  const differ = [...new Set([...Object.keys(expected), ...Object.keys(got)])].filter((id) => expected[id] !== got[id]);
  for (const id of differ) {
    console.error(`${id}: expected ${expected[id] ?? "no such case"}, got ${got[id] ?? "no result"}: ${results.find((r) => r.id === id)?.observed ?? ""}`);
  }
  console.log(`${mode} run: ${results.length} cases, ${differ.length} not as recorded`);
  process.exitCode = differ.length ? 1 : 0;
}
