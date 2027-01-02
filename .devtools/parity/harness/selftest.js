'use strict';

// Tests of the harness itself, for the properties the suite's verdicts depend on and that no
// scenario exercises. Run with `node harness/selftest.js`; exits 0 or 1.
//
// These are here because a suite that reports on someone else's software still has to be
// right about its own. Each case below exists because the behaviour it checks was once wrong.

const http = require('http');
const assert = require('assert');
const { Instance } = require('./lib/instance');
const { checkExpect } = require('./year/replay');
const { queryFlux } = require('./lib/influx');
const { forbidden, invalidLimit } = require('./run-mcp');

const cases = [];
const test = (name, fn) => cases.push({ name, fn });

test('MCP refusals require the actual error, not a failed connection or unrelated error', () => {
	const refusal = (error, victual_status) => ({ result: { isError: true, content: [
		{ type: 'text', text: 'forbidden' },
		{ type: 'text', text: JSON.stringify({ error, victual_status }) }
	] } });
	const badInput = { result: { isError: true, content: [
		{ type: 'text', text: 'Input validation error: Invalid arguments for tool stock_overview: limit: Too small' }
	] } };
	assert.ok(forbidden(refusal('forbidden', 403)));
	assert.ok(invalidLimit(badInput));
	assert.ok(!forbidden(badInput));
	assert.ok(!invalidLimit(refusal('forbidden', 403)));
	for (const call of [
		{ error: new Error('connection reset') },
		{ result: { isError: true, content: [{ type: 'text', text: 'forbidden' }] } },
		refusal('unauthorized', 401), refusal('forbidden', 500), refusal('victual_error', 403)
	]) {
		assert.ok(!forbidden(call));
		assert.ok(!invalidLimit(call));
	}
});

// **A stalled response body must abort within the configured timeout.**
//
// `fetch()` resolves as soon as the response headers arrive. An earlier version cleared the
// abort timer at that point, which left `response.text()` unbounded: a server that sent
// headers and then stalled hung the harness indefinitely. One did — a fixture-stage
// `POST /users` sat for 286 seconds against a 180-second timeout — and a suite whose stated
// timeout does not bound its requests cannot report a bounded failure.
//
// The server here is the minimal reproduction: headers, a first chunk, then silence.
test('a response whose body stalls aborts within the timeout', async () => {
	const server = http.createServer((req, res) => {
		res.writeHead(200, { 'Content-Type': 'application/json', 'Transfer-Encoding': 'chunked' });
		res.write('{"partial":');
		// and never ends, and never writes again
	});
	await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
	const { port } = server.address();

	const timeoutMs = 1500;
	const api = new Instance({
		name: 'stall', baseUrl: `http://127.0.0.1:${port}`, apiKeyHeader: 'X-API-KEY', timeoutMs
	});

	// **Guarded, because the fault being tested is an unbounded wait.** Without this the test
	// reproduces the bug by hanging, which reports nothing and blocks whatever runs it. The
	// guard turns "never returned" into a failure with a number in it.
	const GUARD_MS = timeoutMs * 4;
	const startedAt = Date.now();
	let threw = null;
	let timedOut = false;
	try {
		await Promise.race([
			api.get('/anything').catch((e) => { threw = e; }),
			new Promise((resolve) => setTimeout(() => { timedOut = true; resolve(); }, GUARD_MS))
		]);
	} finally {
		// `close()` alone waits for the open connection, and on the unfixed code that
		// connection is exactly the one that never ends — so the test would hang here
		// instead of at the request, which is no better.
		server.closeAllConnections();
		await new Promise((resolve) => server.close(resolve));
	}
	const elapsed = Date.now() - startedAt;

	assert.ok(!timedOut,
		`the request was still waiting after ${GUARD_MS}ms with a ${timeoutMs}ms timeout — ` +
		'the timeout does not cover reading the response body');
	assert.ok(threw, 'the request should have failed rather than resolving on a truncated body');
	// Generous upper bound: what is being tested is that a bound exists at all, not its
	// precision.
	assert.ok(elapsed < GUARD_MS,
		`aborted after ${elapsed}ms, which is not within a timeout of ${timeoutMs}ms`);
	assert.ok(elapsed >= timeoutMs * 0.5,
		`gave up after ${elapsed}ms, well before the ${timeoutMs}ms timeout — a different fault`);
});

// A response that *does* end is still read whole, so the fix above did not simply break the
// ordinary path.
test('a complete response is still read in full', async () => {
	const payload = { hello: 'world', n: 42 };
	const server = http.createServer((req, res) => {
		res.writeHead(200, { 'Content-Type': 'application/json' });
		res.end(JSON.stringify(payload));
	});
	await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
	const { port } = server.address();

	const api = new Instance({
		name: 'ok', baseUrl: `http://127.0.0.1:${port}`, apiKeyHeader: 'X-API-KEY', timeoutMs: 5000
	});
	try {
		const record = await api.get('/anything');
		assert.strictEqual(record.status, 200);
		assert.deepStrictEqual(record.body, payload);
		assert.strictEqual(record.parseError, null);
	} finally {
		await new Promise((resolve) => server.close(resolve));
	}
});

// **An exact length has to be exact.** `length` was accepted, counted as an assertion and
// never enforced, so `length: 1` passed on two rows — and the fixtures that use it to
// establish an entry is uniquely identified before binding `[0].id` were binding the first of
// however many came back.
test('an exact length assertion rejects the wrong number of rows', async () => {
	const op = { label: 'exactly one row', expect: { status: 200, kind: 'array', length: 1 } };
	const two = { status: 200, body: [{ id: 1 }, { id: 2 }] };
	assert.throws(() => checkExpect(op, two, 'op 1'), /exactly 1 row/,
		'two rows should not satisfy length: 1');
	// and the assertion still accepts what it is meant to accept
	checkExpect(op, { status: 200, body: [{ id: 1 }] }, 'op 1');
});

// **A booking whose amount is not a number is a finding, not a zero.** `Number("garbage")` is
// NaN, NaN propagates through the sum, and `Math.abs(NaN - want) > tol` is *false* — so any
// `rowsSum` assertion was satisfied by a response that could not state its amounts.
test('a non-numeric amount fails the booking-sum assertion', async () => {
	const op = { label: 'a booking of five', expect: { status: 200, kind: 'array', rowsSum: 5 } };
	const garbage = { status: 200, body: [{ id: 1, amount: 'garbage' }] };
	assert.throws(() => checkExpect(op, garbage, 'op 1'), /non-numeric amount/,
		'a NaN sum should not satisfy rowsSum');
	// a real disagreement is still reported as one, rather than as a type complaint
	assert.throws(() => checkExpect(op, { status: 200, body: [{ id: 1, amount: 4 }] }, 'op 1'),
		/moved 4/);
	checkExpect(op, { status: 200, body: [{ id: 1, amount: 5 }] }, 'op 1');
});

// **A name that claims more than it checks is the same defect as one that checks nothing.**
// `rowEquals` only ever examined the first row, so a booking that answered one consume row and
// one row of something else satisfied it. The first-row form is still needed — a transfer
// answers `transfer_from` *and* `transfer_to` — so both forms exist and each is named for what
// it does.
test('firstRowEquals checks the first row, everyRowEquals checks them all', async () => {
	const mixed = { status: 200, body: [{ transaction_type: 'transfer_from' }, { transaction_type: 'transfer_to' }] };

	// The first-row form accepts a genuinely mixed pair, which is why it exists.
	checkExpect({ label: 'a transfer', expect: { status: 200, firstRowEquals: { transaction_type: 'transfer_from' } } },
		mixed, 'op 1');

	// The all-rows form does not.
	assert.throws(
		() => checkExpect({ label: 'a transfer', expect: { status: 200, everyRowEquals: { transaction_type: 'transfer_from' } } },
			mixed, 'op 1'),
		/row 1 of 2 has transaction_type = transfer_to/,
		'a second row of another type should not satisfy everyRowEquals');

	// and it accepts rows that really do agree
	checkExpect({ label: 'a consume', expect: { status: 200, everyRowEquals: { transaction_type: 'consume' } } },
		{ status: 200, body: [{ transaction_type: 'consume' }, { transaction_type: 'consume' }] }, 'op 1');
});

// The Influx queries run at the *end* of a year, so a stalled body there hangs the run at the
// point where it has the most to lose. Same defect as Instance.raw() had, same fix.
test('a stalled Influx response body aborts within the timeout', async () => {
	const server = http.createServer((req, res) => {
		res.writeHead(200, { 'Content-Type': 'application/csv' });
		res.write('#datatype,string\n');
		// and never ends
	});
	await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
	const { port } = server.address();

	const timeoutMs = 1000;
	const GUARD_MS = timeoutMs * 4;
	const startedAt = Date.now();
	let timedOut = false;
	let threw = null;
	try {
		await Promise.race([
			queryFlux({
				url: `http://127.0.0.1:${port}`, token: 't', org: 'o',
				flux: 'from(bucket:"b")', timeoutMs
			}).catch((e) => { threw = e; }),
			new Promise((resolve) => setTimeout(() => { timedOut = true; resolve(); }, GUARD_MS))
		]);
	} finally {
		server.closeAllConnections();
		await new Promise((resolve) => server.close(resolve));
	}
	assert.ok(!timedOut,
		`the Influx query was still waiting after ${GUARD_MS}ms with a ${timeoutMs}ms timeout`);
	assert.ok(threw, 'the query should have failed rather than resolving on a truncated body');
	assert.ok(Date.now() - startedAt < GUARD_MS, 'no bound was applied');
});

(async () => {
	let failed = 0;
	for (const c of cases) {
		try {
			await c.fn();
			console.log(`  \x1b[32mPASS\x1b[0m  ${c.name}`);
		} catch (e) {
			failed++;
			console.log(`  \x1b[31mFAIL\x1b[0m  ${c.name}`);
			console.log(`        ${e.message}`);
		}
	}
	console.log('');
	console.log(failed === 0
		? `\x1b[32m${cases.length} harness self-tests passed\x1b[0m`
		: `\x1b[31m${failed} of ${cases.length} harness self-tests failed\x1b[0m`);
	process.exit(failed === 0 ? 0 : 1);
})();

// **The ADR-0027 entry accepts one instant in two renderings and nothing else** (issue #650).
// Upstream sends a wall clock in its server's zone, the fork sends RFC 3339 in UTC; the entry
// must not become "any two timestamps". Each refusal below is a difference the suite has to
// keep reporting.
test('the ADR-0027 timestamp entry compares instants, not shapes', async () => {
	const { classify } = require('./lib/accepted');
	const step = { method: 'GET', path: '/objects/chores/1' };
	const entryFor = (upstream, victual, pointer = '/body/tracked_time') => {
		const entry = classify(step, { kind: 'value', pointer, upstream, victual });
		return entry === null ? null : entry.id;
	};
	const saved = process.env.PARITY_UPSTREAM_TIMEZONE;
	try {
		delete process.env.PARITY_UPSTREAM_TIMEZONE;
		assert.strictEqual(entryFor('2026-10-04 18:30:00', '2026-10-04T18:30:00.000000Z'), 'adr-0027-timestamps-are-utc-instants', 'control: the same instant');
		assert.strictEqual(entryFor('2026-10-04 18:30:00', '2026-10-04T14:30:00.000000Z'), null, 'a wrong offset is a different instant');
		assert.strictEqual(entryFor('2026-10-04 18:30:00', '2026-10-04T18:30:00.123456Z'), null, 'an invented fraction is a difference');
		assert.strictEqual(entryFor('2026-10-04 18:30:00', '2026-10-04T18:30:00Z'), null, 'the wire rendering has exactly six fractional digits');
		assert.strictEqual(entryFor('2026-10-04 18:30:00', '2026-10-04T18:30:00.000000'), null, 'a fork value with no zone is malformed');
		assert.strictEqual(entryFor('2026-10-04', '2026-10-04T00:00:00.000000Z', '/body/best_before_date'), null, 'a calendar date turned into an instant is a difference');

		process.env.PARITY_UPSTREAM_TIMEZONE = 'America/New_York';
		assert.strictEqual(entryFor('2026-11-01 01:30:00', '2026-11-01T05:30:00.000000Z'), 'adr-0027-timestamps-are-utc-instants', 'the repeated hour is the earlier instant');
		assert.strictEqual(entryFor('2026-11-01 01:30:00', '2026-11-01T06:30:00.000000Z'), null, 'not the later one');
		assert.strictEqual(entryFor('2026-03-08 02:30:00', '2026-03-08T07:30:00.000000Z'), null, 'a skipped wall clock names no instant');
	} finally {
		if (saved === undefined) delete process.env.PARITY_UPSTREAM_TIMEZONE;
		else process.env.PARITY_UPSTREAM_TIMEZONE = saved;
	}
});
