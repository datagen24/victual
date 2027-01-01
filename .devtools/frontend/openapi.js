// Issue #796. Compare Swagger UI with the document this browser actually received.
const { chromium } = require('playwright');
const assert = require('node:assert/strict');

(async () =>
{
	const browser = await chromium.launch({ headless: true, executablePath: process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH });
	try
	{
		const page = await browser.newPage();
		const base = process.argv[2] || 'http://127.0.0.1:8085';
		await page.goto(base + '/');
		const [response] = await Promise.all([
			page.waitForResponse(r => new URL(r.url()).pathname === '/api/openapi/specification'),
			page.goto(base + '/api')
		]);
		assert.equal(response.status(), 200);
		const spec = await response.json();
		assert.equal(spec.openapi, '3.2.0');
		const expected = Object.entries(spec.paths).flatMap(([path, item]) => Object.keys(item)
			.filter(method => /^(get|post|put|delete|patch|options|head|trace|query)$/.test(method))
			.map(method => method.toUpperCase() + ' ' + path));
		const blocks = page.locator('#swagger-ui .opblock');
		await blocks.first().waitFor();
		const rendered = await blocks.evaluateAll(nodes => nodes.map(node =>
			node.querySelector('.opblock-summary-method').textContent.trim() + ' ' +
			node.querySelector('.opblock-summary-path').textContent.replace(/\u200b/g, '').trim()));
		assert.deepEqual([...new Set(rendered)].sort(), expected.sort());
		const index = rendered.indexOf('GET /system/info');
		assert.notEqual(index, -1);
		const info = blocks.nth(index);
		await info.locator('.opblock-summary').click();
		await info.locator('tr[data-code="200"]').waitFor();
		assert.equal(await page.locator('#swagger-ui .errors-wrapper:visible').count(), 0);
		console.log('Swagger UI rendered ' + expected.length + ' operations and the system information response.');
	}
	finally
	{
		await browser.close();
	}
})().catch(error => { console.error(error); process.exitCode = 1; });
