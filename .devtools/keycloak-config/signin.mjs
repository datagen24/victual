// Signing in to Victual through Keycloak in a real browser (plan 47 gate B, extended): a real
// Keycloak with deploy/keycloak applied and a real Victual. Prints one line per case and exits 1
// when one fails. README.md, "Signing in with a browser", says how to run it.
//
// The people and their link are seeded with psql. It turns the requirement on and stops Keycloak for
// the last cases, then starts Keycloak and turns it off again. Everything it touches must be a
// throwaway.
import { execFileSync } from "node:child_process";
import { randomBytes } from "node:crypto";
import { mkdirSync } from "node:fs";
import { createRequire } from "node:module";
import { join } from "node:path";
import * as L from "./lib.mjs";

const { chromium } = createRequire(import.meta.url)("playwright");
const VICTUAL = L.ENV.VICTUAL_API_AUDIENCE.replace(/\/api$/, "");
const RUN = randomBytes(4).toString("hex");
const PASSWORD = randomBytes(12).toString("hex");
const SHOTS = process.env.SCREENSHOTS;
if (SHOTS) mkdirSync(SHOTS, { recursive: true });

let failed = 0;
const check = (name, ok, seen = "") => {
  if (!ok) failed++;
  console.log(`${ok ? "pass" : "FAIL"}  ${name}${seen ? `: ${seen}` : ""}`);
};
const psql = (sql) => execFileSync("psql", ["-qtAX", "-v", "ON_ERROR_STOP=1", "-c", sql], { encoding: "utf8" }).trim();
const harness = (command) => execFileSync(join(L.HERE, "run.sh"), [command], { stdio: "ignore" });

const names = { linked: `linked-${RUN}`, unlinked: `unlinked-${RUN}`, admin: `admin-${RUN}` };
const browser = await chromium.launch();

/** A page in a browser of its own, which records where it was sent. */
async function open() {
  const page = await (await browser.newContext({ viewport: { width: 1100, height: 760 } })).newPage();
  page.setDefaultTimeout(10000);
  page.on("pageerror", (error) => check("no error in the page", false, error.message));
  page.sent = [];
  page.on("request", (request) => request.isNavigationRequest() && page.sent.push(request.url()));
  return page;
}
const shot = (page, name) => SHOTS && page.screenshot({ path: join(SHOTS, `${name}.png`), fullPage: true });
const settle = (page) => page.waitForLoadState("networkidle");
const message = async (page) => (await page.locator(".alert, #login-error").allInnerTexts()).join(" ").trim();
const isIn = async (page) => !/\/login/.test(page.url()) && (await page.locator(".logout-button").count()) > 0;

async function withPassword(page, username, password = PASSWORD) {
  await page.goto(`${VICTUAL}/login`);
  await page.fill("#username", username);
  await page.fill("#password_input", password);
  await Promise.all([page.waitForNavigation(), page.keyboard.press("Enter")]);
  await settle(page);
}
/** Signs in from the login page; returns whether Keycloak asked for a password. */
async function withKeycloak(page, username) {
  await page.click("#provider-login-button");
  await settle(page);
  if (!(await page.locator("#kc-login").count())) return false;
  // Asked again, Keycloak keeps the account; this is its button to choose another one
  if (!(await page.locator("#username").isVisible())) { await page.click("#reset-login"); await settle(page); }
  await page.fill("#username", username);
  await page.fill("#password", PASSWORD);
  await Promise.all([page.waitForURL((url) => url.href.startsWith(VICTUAL)), page.click("#kc-login")]);
  await settle(page);
  return true;
}
async function logOut(page) {
  page.sent = [];
  await page.evaluate(() => document.querySelector('form[action$="/logout"]').submit());
  await page.waitForURL(`${VICTUAL}/login*`);
  await settle(page);
}

// Exercise the binding form with a disposable identity. workload.mjs checks real
// client credentials and the disabler separately, against the cluster.
async function serviceBinding(page) {
  const account = `sync-${RUN}`, pkg = `locations-${RUN}`;
  const client = `browser-client-${RUN}`, subject = `browser-subject-${RUN}`;
  const inventory = () => page.evaluate(async () => {
    const response = await fetch("/api/service-accounts");
    if (!response.ok) throw new Error(`Service inventory returned ${response.status}`);
    return response.json();
  });
  const submit = (button) => Promise.all([page.waitForNavigation(), button.click()]);
  async function confirm(button) {
    await button.click();
    await submit(page.locator(".bootbox .btn-danger"));
  }

  await page.goto(`${VICTUAL}/services`);
  await page.fill("#service-name", account);
  await submit(page.locator("#service-create button"));
  await page.fill("#package-name", pkg);
  await page.selectOption("#workload-read", "LOCATIONS_READ");
  await page.click("#add-workload-read");
  await submit(page.locator("#service-publish button[type=submit]"));

  await page.locator("details").filter({ has: page.locator("#service-bind") }).locator("summary").click();
  await page.selectOption("#service-account", { label: account });
  await page.fill("#service-client", client);
  await page.fill("#service-subject", subject);
  await page.selectOption("#service-package", { label: `${pkg} · 1` });
  await submit(page.locator("#service-bind button"));
  const { accounts, credentials, versions } = await inventory();
  const owner = accounts.find((a) => a.name === account);
  const pin = credentials.find((c) => c.client_id === client);
  const version = versions.find((v) => v.package === pkg && v.version === 1);
  check("the browser binds a workload to its own location read package",
    owner && pin && pin.service_account_id === owner.id && pin.subject === subject && !pin.revoked &&
    pin.package === pkg && pin.version === 1 && version?.leaves.length === 1 && version.leaves[0] === "LOCATIONS_READ");

  const row = page.locator("#service-credentials tr").filter({ hasText: client });
  await confirm(row.locator(".revoke-credential"));
  const after = await inventory();
  check("revoking one credential leaves the service account active",
    after.credentials.some((c) => c.client_id === client && c.revoked) &&
    after.accounts.some((a) => a.name === account && !a.revoked) &&
    await row.isVisible() && await row.locator(".revoke-credential").count() === 0);
  await confirm(page.locator("#service-accounts tr").filter({ hasText: account }).locator(".revoke-account"));
  await confirm(page.locator(`#service-versions tr[data-package="${pkg}"] .retire-version`));
}

let stopped = false;
try {
  for (const username of [names.linked, names.unlinked]) {
    await L.kc.call("POST", "/users", { username, enabled: true, email: `${username}@example.invalid`, emailVerified: true, firstName: "A", lastName: "B", credentials: [{ type: "password", value: PASSWORD, temporary: false }] });
  }
  const [person] = await L.kc.call("GET", `/users?username=${names.linked}&exact=true`);
  const hash = execFileSync("php", ["-r", "echo password_hash($argv[1], PASSWORD_ARGON2ID);", PASSWORD], { encoding: "utf8" });
  psql(`DELETE FROM oauth_login_settings;
    UPDATE users SET password = '${hash}', must_change_password = 0 WHERE id = 1;
    INSERT INTO users (username, password) VALUES ('${names.linked}', '${hash}'), ('${names.unlinked}', '${hash}'), ('${names.admin}', '${hash}');
    INSERT INTO user_permissions (user_id, permission_id) SELECT u.id, p.id FROM users u, permission_hierarchy p
      WHERE (u.username = '${names.admin}' AND p.name = 'ADMIN') OR (u.username IN ('${names.linked}', '${names.unlinked}') AND p.name = 'STOCK_VIEW');
    INSERT INTO user_identities (issuer, subject, user_id) SELECT '${L.ISSUER}', '${person.id}', id FROM users WHERE username = '${names.linked}'`);
  const bootstrap = psql("SELECT username FROM users WHERE id = 1");

  // Optional: both ways work
  const page = await open();
  await page.goto(`${VICTUAL}/login`);
  await shot(page, "login");
  await withKeycloak(page, names.unlinked);
  check("an account without a link is refused", /\/login/.test(page.url()), await message(page));
  await shot(page, "not-linked");
  check("after that Keycloak asks again instead of answering for the same account", await withKeycloak(page, names.linked));
  check("a linked account signs in", await isIn(page), page.url());
  await logOut(page);
  check("logging out ends the Keycloak session", page.sent.some((url) => url.startsWith(`${L.ISSUER}/protocol/openid-connect/logout?`)) && (await withKeycloak(page, names.linked)));
  const member = await open();
  await withPassword(member, names.linked);
  check("a password logs in too", await isIn(member));
  await logOut(member);
  check("logging out of that session does not involve Keycloak", !member.sent.some((url) => url.startsWith(L.KC)));
  await withPassword(member, names.linked);

  const admin = await open();
  await withPassword(admin, bootstrap);
  await serviceBinding(admin).catch((error) => check("binding and revoking a workload", false, error.stack));

  // Required: turned on by the bootstrap administrator, with both confirmations
  await admin.goto(`${VICTUAL}/signinsettings`);
  await settle(admin);
  await shot(admin, "settings");
  check("the page lists who has no link", (await admin.locator("#unlinked-users-table").innerText()).includes(names.unlinked));
  await admin.click("#login-requirement-button");
  for (const name of ["confirm", "confirm-again"]) {
    await admin.waitForTimeout(700);
    await shot(admin, name);
    await admin.locator(".bootbox .btn-success").last().click();
  }
  await admin.waitForSelector('#login-requirement-button[data-required="false"]');
  check("Keycloak is required after two confirmations", true);
  await shot(admin, "required");
  await member.goto(`${VICTUAL}/stockoverview`);
  check("the member's password session has ended", /\/login/.test(member.url()));
  await page.goto(`${VICTUAL}/stockoverview`);
  check("the member's Keycloak session goes on", await isIn(page));
  await withPassword(member, names.linked);
  check("the member's password is refused", /\/login/.test(member.url()), await message(member));
  await shot(member, "password-refused");
  await withPassword(member, names.linked, "not-the-password");
  check("a wrong password does not say so", !/Keycloak/.test(await message(member)), await message(member));
  await withKeycloak(member, names.linked);
  check("the member signs in through Keycloak", await isIn(member));

  // Keycloak stopped
  harness("stop");
  stopped = true;
  const outage = await open();
  await outage.goto(`${VICTUAL}/login`);
  await outage.click("#provider-login-button");
  await settle(outage);
  check("Keycloak down: the login page says so", outage.url().startsWith(VICTUAL) && /reached/.test(await message(outage)), await message(outage));
  await shot(outage, "keycloak-down");
  for (const [who, username] of [["the bootstrap administrator", bootstrap], ["a second administrator", names.admin]]) {
    const other = await open();
    await withPassword(other, username);
    check(`Keycloak down: ${who} logs in with the password`, await isIn(other));
  }
  await withPassword(outage, names.unlinked);
  check("Keycloak down: a member's password is still refused", /\/login/.test(outage.url()));
} catch (error) {
  check("the run", false, error.stack);
} finally {
  await browser.close();
  if (stopped) harness("start");
  psql(`DELETE FROM oauth_login_settings; DELETE FROM users WHERE username IN ('${Object.values(names).join("','")}')`);
}
process.exit(failed ? 1 : 0);
