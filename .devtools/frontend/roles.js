// Role create/edit and direct-vs-inherited grant behavior in a real browser.
// Run against a disposable authenticated/admin or demo instance: node roles.js <url>.
const { chromium } = require('playwright');
const assert = require('node:assert/strict');
(async () =>
{
	const browser = await chromium.launch({ headless: true, executablePath: process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH });
	try
	{
		const page = await browser.newPage();
		const base = process.argv[2] || 'http://127.0.0.1:8085';
		const token = Date.now().toString(36).toUpperCase();
		const payload = '<img src=x onerror=window.__xss=1> ' + token;
		await page.goto(base + '/role/new');
		await page.locator('#role-name').fill(payload);
		await page.locator('#role-code').fill('TEST_' + token);
		await page.locator('[data-permission-name=STOCK_VIEW]').check();
		// Fail only the grants step. A creator can retry it without editing the new role.
		const covered = page.locator('[data-permission-name=STOCK_ENTRIES_READ]');
		assert.equal(await covered.isDisabled(), true);
		const saves = [];
		page.on('request', request =>
		{
			const path = new URL(request.url()).pathname;
			if (path.startsWith('/api/roles') && request.method() !== 'GET') saves.push(request.method() + ' ' + path);
		});
		await page.route('**/api/roles/*/permissions', route => route.fulfill({
			status: 500, contentType: 'application/json', body: '{"error_message":"forced"}'
		}), { times: 1 });
		await page.locator('#role-save').click();
		await page.waitForFunction(() => Victual.EditObjectId && !document.querySelector('#role-save').disabled);
		const id = await page.evaluate(() => Victual.EditObjectId);
		assert.equal(await covered.isDisabled(), true, 'a grant covered by STOCK_VIEW stays read-only after failure');
		assert.equal(await page.locator('[data-permission-name=STOCK_VIEW]').isEnabled(), true);
		for (const field of ['code', 'name', 'description']) assert.equal(await page.locator('#role-' + field).isDisabled(), true);
		await page.locator('#role-save').click();
		await page.waitForURL('**/roles');
		assert.deepEqual(saves, ['POST /api/roles', 'PUT /api/roles/' + id + '/permissions', 'PUT /api/roles/' + id + '/permissions']);
		assert.equal(await page.evaluate(() => window.__xss), undefined);
		const row = page.locator('tr').filter({ hasText: 'TEST_' + token });
		await row.locator('.role-delete-button').click();
		await page.locator('.bootbox-body').waitFor();
		assert.ok((await page.locator('.bootbox-body').innerText()).includes(payload));
		assert.equal(await page.locator('.bootbox-body img').count(), 0);
		await page.getByRole('button', { name: 'No', exact: true }).click();
		await row.locator('a').click();
		await page.locator('[data-permission-name=STOCK_VIEW]:checked').waitFor();
		assert.equal(await page.locator('#role-code').isDisabled(), true);

		async function api(path, method = 'GET', body)
		{
			return page.evaluate(async ({ path, method, body }) =>
			{
				const response = await fetch('/api/' + path, { method, headers: { 'Content-Type': 'application/json' }, body: body === undefined ? undefined : JSON.stringify(body) });
				if (!response.ok) throw new Error(await response.text());
				return response.status === 204 ? null : response.json();
			}, { path, method, body });
		}
		await api('users', 'POST', { username: 'role-browser-' + token, password: 'test fixture only' });
		const user = (await api('users')).find(user => user.username === 'role-browser-' + token);
		const permissions = await api('users/' + user.id + '/permissions');
		const stock = permissions.find(p => p.permission_name === 'STOCK_VIEW').permission_id;
		await api('users/' + user.id + '/permissions', 'PUT', { permissions: [stock] });
		const roles = await api('roles');
		await page.goto(base + '/user/' + user.id + '/permissions');
		await page.locator('#user-roles').selectOption(roles.filter(r => ['CHILD', 'GUEST'].includes(r.code)).map(r => String(r.id)));
		await Promise.all([page.waitForNavigation(), page.locator('#roles-save').click()]);
		const cb = page.locator('[data-permission-name=STOCK_VIEW]');
		assert.equal(await cb.isChecked(), true);
		assert.equal(await cb.isDisabled(), true);
		// A failed role assignment must preserve the inherited grant until a successful reload.
		await page.route('**/api/users/*/roles', route => route.fulfill({
			status: 500, contentType: 'application/json', body: '{"error_message":"forced"}'
		}), { times: 1 });
		await Promise.all([
			page.waitForResponse(response => response.url().endsWith('/api/users/' + user.id + '/roles') && response.status() === 500),
			page.locator('#roles-save').click()
		]);
		await page.waitForFunction(() => !document.querySelector('#roles-save').disabled);
		assert.equal(await cb.isDisabled(), true, 'inherited grants stay read-only on retry');
		assert.equal(await page.locator('#user-roles').isEnabled(), true);
		await page.locator('#user-roles').selectOption([]);
		await Promise.all([page.waitForNavigation(), page.locator('#roles-save').click()]);
		assert.equal(await cb.isChecked(), true);
		assert.equal(await cb.isDisabled(), false);
		// Since migration 0320 STOCK_VIEW is a bundle of plan 42's read leaves, which the user
		// resolves through it: compare what is held outside STOCK_VIEW's subtree.
		const held = await api('users/' + user.id + '/permissions');
		const byId = new Map(held.map(p => [p.permission_id, p]));
		const underStockView = p =>
		{
			for (let parent = byId.get(p.parent); parent; parent = byId.get(parent.parent))
			{
				if (parent.permission_id === stock) return true;
			}
			return false;
		};
		assert.deepEqual(held.filter(p => p.has_permission && !underStockView(p)).map(p => p.permission_name), ['STOCK_VIEW']);
		assert.ok(held.filter(p => p.has_permission && underStockView(p)).every(p => p.permission_name.endsWith('_READ') || p.permission_name.startsWith('CONSUMPTION_')),
			'STOCK_VIEW confers reads, and the consumption writes plan 42 gates by it alone');
		await Promise.all([page.waitForNavigation(), page.locator('#permission-save').click()]);
		console.log('ROLE BROWSER CHECKS PASSED');
	}
	finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
