// Role and group administration and direct-vs-inherited grants in a real browser.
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
		const permission = name => page.locator('.permission-cb[data-permission-name="' + name + '"]');
		const item = name => page.locator('.permission-item').filter({ has: permission(name) });
		const direct = () => page.locator('.permission-cb[data-direct="1"]').evaluateAll(nodes => nodes.map(node => node.dataset.permissionName).sort());
		const filter = page.locator('#permission-filter');
		await filter.fill('products_create');
		assert.equal(await page.locator('.permission-item:visible').count(), 1);
		assert.match(await item('PRODUCTS_CREATE').locator('.permission-label').innerText(), /Create products/i);
		assert.ok(await page.locator('.permission-feature:visible').locator('.permission-resource:visible').count());
		await permission('PRODUCTS_CREATE').check();
		assert.deepEqual(await direct(), ['PRODUCTS_CREATE'], 'a write does not imply reads');
		const reads = item('PRODUCTS_CREATE').locator('.permission-requires');
		assert.equal(await reads.locator('.badge-warning').count(), 6);
		await reads.locator('.permission-add-reads').click();
		assert.deepEqual(await direct(), ['LOCATIONS_READ', 'PRODUCTS_CREATE', 'PRODUCTS_READ', 'PRODUCT_BARCODES_READ',
			'PRODUCT_GROUPS_READ', 'QUANTITY_UNITS_READ', 'STORES_READ']);
		assert.equal(await reads.locator('.badge-warning').count(), 0);
		await filter.fill('');
		await page.locator('#permission-granted').check();
		assert.equal(await page.locator('.permission-item:visible').count(), 7);
		await page.locator('#permission-granted').uncheck();
		const bundle = item('MASTER_DATA_ADD').locator('.permission-bundle');
		assert.match(await bundle.locator('summary').innerText(), /All of these/);
		await bundle.locator('summary').click();
		assert.match(await bundle.innerText(), /PRODUCTS_CREATE/);
		await permission('MASTER_DATA_ADD').check();
		assert.ok(await permission('PRODUCTS_CREATE').isDisabled());
		await item('PRODUCTS_CREATE').locator('.permission-overlap').click();
		assert.ok(await permission('PRODUCTS_CREATE').isChecked(), 'the bundle still covers the removed direct grant');
		await permission('MASTER_DATA_ADD').uncheck();
		assert.equal(await permission('PRODUCTS_CREATE').isChecked(), false);
		// The six product creation reads remain selected. Editing an existing product
		// also loads conversions and substitutions. Location forms need storage classes.
		const missing = name => item(name).locator('[data-read].badge-warning').evaluateAll(nodes => nodes.map(node => node.dataset.read).sort());
		await permission('PRODUCTS_UPDATE').check();
		assert.deepEqual(await missing('PRODUCTS_UPDATE'), ['PRODUCT_SUBSTITUTIONS_READ', 'QUANTITY_UNIT_CONVERSIONS_READ']);
		await item('PRODUCTS_UPDATE').locator('.permission-add-reads').click();
		assert.deepEqual(await missing('PRODUCTS_UPDATE'), []);
		await permission('LOCATIONS_CREATE').check();
		assert.deepEqual(await missing('LOCATIONS_CREATE'), ['STORAGE_CLASSES_READ']);
		await item('LOCATIONS_CREATE').locator('.permission-add-reads').click();
		assert.deepEqual(await missing('LOCATIONS_CREATE'), []);
		assert.equal(await permission('STOCK_ENTRIES_READ').isChecked(), false, 'adding form reads does not grant stock access');
		await page.reload();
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
		assert.match(await page.locator('.bootbox-body').innerText(), /No effective permissions will change/);
		await page.getByRole('button', { name: 'Cancel', exact: true }).click();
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
		const overlap = item('STOCK_VIEW').locator('.permission-overlap');
		await overlap.click();
		assert.equal(await cb.getAttribute('data-direct'), '0');
		assert.equal(await cb.isChecked(), true, 'removing a direct grant preserves the inherited permission');
		await overlap.click();
		assert.equal(await cb.getAttribute('data-direct'), '1');
		await permission('LOCATIONS_CREATE').check();
		assert.deepEqual(await missing('LOCATIONS_CREATE'), []);
		assert.equal(await item('LOCATIONS_CREATE').locator('.permission-add-reads').isVisible(), false,
			'inherited location, storage class and quantity unit reads need no additional direct grant');
		await permission('LOCATIONS_CREATE').uncheck();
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

		const groupName = 'Group ' + token;
		const memberName = 'group-member-' + token + ' <staff>';
		await api('users', 'POST', { username: 'group-member-' + token + ' &lt;staff&gt;', password: 'test fixture only' });
		const member = (await api('users')).find(row => row.username === memberName);
		assert.ok(member, 'the API stores the literal username');
		await api('users/' + member.id + '/roles', 'PUT', { roles: [] });
		// The group will cover this temporary grant through its STOCK_VIEW bundle.
		const entryRead = permissions.find(p => p.permission_name === 'STOCK_ENTRIES_READ').permission_id;
		const memberGrants = 'users/' + member.id + '/permissions';
		await api(memberGrants, 'PUT', { permissions: [entryRead] });
		await page.goto(base + '/group/new');
		await page.locator('#group-name').fill(groupName);
		await Promise.all([page.waitForURL('**/groups'), page.getByRole('button', { name: 'Save group details' }).click()]);
		const group = (await api('groups')).find(row => row.name === groupName);
		await Promise.all([
			page.waitForURL('**/group/' + group.id),
			page.locator('tr').filter({ hasText: groupName }).locator('a').click()
		]);

		const impact = page.locator('.bootbox-body');
		const confirm = name => page.locator('.bootbox').getByRole('button', { name, exact: true });
		await page.locator('#group-roles').selectOption(String(id));
		await page.getByRole('button', { name: 'Preview role changes' }).click();
		await impact.waitFor();
		assert.match(await impact.innerText(), /No effective permissions will change/);
		assert.deepEqual((await api('groups/' + group.id)).roles, []);
		await Promise.all([page.waitForNavigation(), confirm('Save').click()]);
		assert.deepEqual((await api('groups/' + group.id)).roles, [Number(id)]);

		await page.locator('#group-members').selectOption(String(member.id));
		await page.getByRole('button', { name: 'Preview membership changes' }).click();
		await impact.waitFor();
		const membershipImpact = await impact.innerText();
		assert.ok(membershipImpact.includes(memberName));
		assert.match(membershipImpact, /Permissions gained:/);
		assert.match(membershipImpact, /API keys affected: 0.*OAuth grants affected: 0/);
		assert.equal(await impact.locator('staff').count(), 0);
		await confirm('Cancel').click();
		await impact.waitFor({ state: 'hidden' });
		assert.deepEqual((await api('groups/' + group.id)).members, []);
		await page.getByRole('button', { name: 'Preview membership changes' }).click();
		await Promise.all([page.waitForNavigation(), confirm('Save').click()]);
		assert.deepEqual((await api('groups/' + group.id)).members, [Number(member.id)]);

		// Save the removal and check the persisted sources, not just the editor's ticks.
		const memberEditor = base + '/user/' + member.id + '/permissions';
		const entrySources = page.locator('#permission-sources tr').filter({ has: page.getByText('STOCK_ENTRIES_READ', { exact: true }) });
		await page.goto(memberEditor);
		await page.getByRole('link', { name: 'Explain user access' }).click();
		assert.match(await entrySources.innerText(), /Direct grant/);
		assert.ok((await entrySources.innerText()).includes(groupName));
		await page.goto(memberEditor);
		await item('STOCK_ENTRIES_READ').getByRole('button', { name: 'Remove direct grant' }).click();
		await Promise.all([page.waitForNavigation(), page.locator('#permission-save').click()]);
		assert.deepEqual(await direct(), []);
		assert.ok(await covered.isChecked() && await covered.isDisabled());
		await page.getByRole('link', { name: 'Explain user access' }).click();
		assert.doesNotMatch(await entrySources.innerText(), /Direct grant/);
		assert.ok((await entrySources.innerText()).includes(groupName));
		assert.ok((await api(memberGrants)).find(p => p.permission_id === entryRead).has_permission);

		await page.goto(base + '/role/' + id);
		await page.locator('[data-permission-name=STOCK_VIEW]').uncheck();
		await page.locator('#role-description').fill('Pending description ' + token);
		await page.locator('#role-save').click();
		await impact.waitFor();
		assert.ok((await impact.innerText()).includes(memberName));
		assert.match(await impact.innerText(), /Permissions lost:/);
		await confirm('Cancel').click();
		await impact.waitFor({ state: 'hidden' });
		assert.equal((await api('roles')).find(role => role.id === id).description, roles.find(role => role.id === id).description);
		assert.equal(await page.locator('#role-save').isEnabled(), true);

		// A shared role can be deleted from the list without ever opening its grants.
		await page.goto(base + '/roles');
		await row.locator('.role-delete-button').click();
		await impact.waitFor();
		assert.ok((await impact.innerText()).includes(memberName));
		assert.match(await impact.innerText(), /Permissions lost:/);
		assert.equal(await impact.locator('img, staff').count(), 0);
		await confirm('Cancel').click();
		await impact.waitFor({ state: 'hidden' });
		assert.equal(await row.locator('.role-delete-button').isEnabled(), true);
		assert.deepEqual((await api('groups/' + group.id)).roles, [Number(id)]);

		await page.goto(base + '/group/' + group.id);
		await page.locator('#group-delete').click();
		await impact.waitFor();
		assert.ok((await impact.innerText()).includes(memberName));
		assert.match(await impact.innerText(), /Permissions lost:/);
		await Promise.all([page.waitForURL('**/groups'), confirm('Delete group').click()]);
		assert.ok(!(await api('groups')).some(row => row.id === group.id));
		assert.ok(!(await api(memberGrants)).some(p => p.has_permission), 'deleting the last source removes the inherited access');
		await api('users/' + member.id, 'DELETE');

		await api('users/' + user.id + '/permissions', 'PUT', { permissions: [] });
		await api('users/' + user.id + '/roles', 'PUT', { roles: [Number(id)] });
		await page.goto(base + '/roles');
		await row.locator('.role-delete-button').click();
		await impact.waitFor();
		assert.ok((await impact.innerText()).includes(user.username));
		assert.match(await impact.innerText(), /Permissions lost:/);
		await Promise.all([page.waitForNavigation(), confirm('Delete role').click()]);
		assert.ok(!(await api('roles')).some(role => role.id === id));
		assert.deepEqual(await api('users/' + user.id + '/roles'), []);

		// An actual static pin exercises the same preview and confirmation as a Keycloak credential.
		const services = () => api('service-accounts');
		const calendar = 'special-key/calendar-sharing';
		const secret = new URL((await api('calendar/ical/sharing-link')).url, base).searchParams.get('secret');
		const credential = (await services()).credentials.find(item => item.package === calendar && !item.revoked);
		assert.ok(secret && credential);
		await page.goto(base + '/services');
		assert.ok(!(await page.content()).includes(secret), 'the services page must not disclose a sharing secret');
		assert.equal(await page.locator('#workload-read option').count(), 10);
		await page.locator('#workload-read').selectOption('PRODUCTS_READ');
		assert.equal(await page.locator('#package-permissions').inputValue(), '');
		await page.locator('#add-workload-read').click();
		await page.locator('#add-workload-read').click();
		assert.equal(await page.locator('#package-permissions').inputValue(), 'PRODUCTS_READ');
		const serviceName = 'Sync ' + token + ' <staff>';
		await page.locator('#service-name').fill(serviceName);
		await Promise.all([page.waitForNavigation(), page.locator('#service-create button').click()]);
		const serviceRow = page.locator('#service-accounts tr').filter({ hasText: serviceName });
		assert.equal(await serviceRow.locator('staff').count(), 0);
		await serviceRow.locator('.revoke-account').click();
		await Promise.all([page.waitForNavigation(), confirm('Confirm').click()]);
		assert.ok((await services()).accounts.find(item => item.name === serviceName).revoked);

		const original = page.locator('#service-versions tr[data-package="special-key/calendar-sharing"][data-version="1"]');
		await original.locator('.copy-version').click();
		assert.equal(await page.locator('#package-name').inputValue(), calendar);
		assert.equal(await page.locator('#workload-reads').isVisible(), false);
		assert.ok((await page.locator('#package-permissions').inputValue()).includes('STOCK_VIEW'));
		await page.locator('#package-permissions').fill('CALENDAR_VIEW');
		await Promise.all([page.waitForNavigation(), page.locator('#service-publish button[type=submit]').click()]);
		const versions = (await services()).versions.filter(item => item.package === calendar);
		const narrowed = versions[versions.length - 1].version;
		const pin = async () => (await services()).credentials.find(item => item.id === credential.id).version;
		assert.equal(await pin(), credential.version, 'publishing a package does not move the subscription');
		async function previewPin(version)
		{
			await page.locator('#move-source').selectOption('credential-' + credential.id);
			await page.locator('#move-destination').selectOption({ label: calendar + ' · ' + version });
			await page.locator('#service-move button').click();
			await impact.waitFor();
			assert.ok((await impact.innerText()).includes('Credential IDs: ' + credential.id));
		}
		await previewPin(narrowed);
		await confirm('Cancel').click();
		await impact.waitFor({ state: 'hidden' });
		assert.equal(await pin(), credential.version);
		await previewPin(narrowed);
		await Promise.all([page.waitForNavigation(), confirm('Save').click()]);
		assert.equal(await pin(), narrowed);
		await previewPin(credential.version);
		await Promise.all([page.waitForNavigation(), confirm('Save').click()]);
		assert.equal(await pin(), credential.version);
		await page.locator('#service-versions tr[data-package="special-key/calendar-sharing"][data-version="' + narrowed + '"] .retire-version').click();
		await Promise.all([page.waitForNavigation(), confirm('Confirm').click()]);
		assert.ok((await services()).versions.find(item => item.package === calendar && item.version === narrowed).retired);
		console.log('ROLE BROWSER CHECKS PASSED');
	}
	finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
