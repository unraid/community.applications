/* Makes the JavaScript tests say what they are doing.

   Tests take `assert` and `test` from here instead of from node:
     const { assert, test } = require('./chatty.cjs');

   Both work like the ones from node:assert/strict and node:test, except that a test function gets no
   `done` callback: return a promise instead. Each assertion also prints
   what it tests, the condition as written in the test, where it is, and whether it passed. A test
   that printed a FAIL never ends with exit code 0. */
const realAssert = require('node:assert/strict');
const nodeTest = require('node:test');
const fs = require('node:fs');
const path = require('node:path');
const { inspect } = require('node:util');

// On macOS output to a pipe is written later, so a test that ends with an error would lose its last lines.
for (const stream of [process.stdout, process.stderr]) stream._handle?.setBlocking?.(true);

const file = path.basename(process.argv[1] || 'test');
let passed = 0;
let failed = 0;
let expectingThrow = 0; // inside assert.throws(), where a failed assertion can be what the test wants

const say = text => console.log(text);
const show = (value, limit = 200) => {
	const text = inspect(value, { depth: 4, breakLength: Infinity, compact: true, maxStringLength: limit, maxArrayLength: 20 });
	return text.length > limit ? `${text.slice(0, limit)}… (shortened)` : text;
};
const oneLine = text => text.replace(/\s+/g, ' ').trim();
const shorten = (text, limit = 240) => text.length > limit ? `${text.slice(0, limit)}…` : text;

const sources = new Map();
function linesOf(name) {
	if (!sources.has(name)) sources.set(name, fs.readFileSync(name, 'utf8').split('\n'));
	return sources.get(name);
}

/** The place in a test file that called the assertion, or null. */
function callSite() {
	const limit = Error.stackTraceLimit;
	Error.stackTraceLimit = 30;
	const { stack } = new Error();
	Error.stackTraceLimit = limit;
	for (const line of stack.split('\n').slice(1)) {
		const match = line.match(/\(?((?:file:\/\/)?\/[^()]*):(\d+):(\d+)\)?$/);
		if (match && path.dirname(match[1]) === __dirname && match[1] !== __filename) {
			return { file: match[1], line: Number(match[2]), column: Number(match[3]) };
		}
	}
	return null;
}

/** The arguments of the call at this place, as written in the test. */
const written = new Map();
function argumentsAt(site) {
	const key = `${site.file}:${site.line}:${site.column}`;
	if (!written.has(key)) written.set(key, readArguments(site));
	return written.get(key);
}
function readArguments(site) {
	const lines = linesOf(site.file);
	const text = [lines[site.line - 1].slice(site.column - 1), ...lines.slice(site.line, site.line + 60)].join('\n');
	const args = [];
	let depth = 0, start = 0, last = '';
	for (let i = text.indexOf('('); i >= 0 && i < text.length; i++) {
		const c = text[i];
		if (c === '/' && text[i + 1] === '/') { i = text.indexOf('\n', i); if (i < 0) break; continue; }
		if (c === '/' && text[i + 1] === '*') { i = text.indexOf('*/', i + 2) + 1; if (!i) break; continue; }
		const regex = c === '/' && (last === '' || '(,=:&|!?{};[>'.includes(last));
		if (regex || c === "'" || c === '"' || c === '`') {
			let inClass = false;
			for (i++; i < text.length; i++) {
				if (text[i] === '\\') i++;
				else if (regex && text[i] === '[') inClass = true;
				else if (regex && text[i] === ']') inClass = false;
				else if (text[i] === c && !inClass) break;
			}
			last = 'x';
			continue;
		}
		if ('([{'.includes(c)) { if (depth++ === 0) start = i + 1; }
		else if (')]}'.includes(c)) {
			if (--depth === 0) { args.push(text.slice(start, i)); return args.map(arg => arg.replace(/\s*\n\s*/g, ' ').trim()).filter(Boolean); }
		} else if (c === ',' && depth === 1) { args.push(text.slice(start, i)); start = i + 1; }
		if (/\S/.test(c)) last = c;
	}
	return null;
}

/** Print the comment that introduces the lines leading up to an assertion, once. */
const notes = new Set();
const lastLine = new Map();
function introduce(site) {
	const lines = linesOf(site.file);
	const previous = lastLine.get(site.file) || 0;
	lastLine.set(site.file, site.line);
	const stop = Math.max(previous < site.line ? previous : 0, site.line - 15);
	for (let end = site.line - 2; end >= stop; end--) {
		if (!/^\s*(\/\/|\/\*.*\*\/\s*$)/.test(lines[end])) continue;
		let first = end;
		while (first > 0 && /^\s*\/\//.test(lines[first]) && /^\s*\/\//.test(lines[first - 1])) first--;
		const key = `${site.file}:${end}`;
		if (first > 0 && !notes.has(key)) {
			notes.add(key);
			say(`\n  # ${oneLine(lines.slice(first, end + 1).map(line => line.replace(/^\s*\/[/*]+|\*\/\s*$/g, '')).join(' '))}`);
		}
		return;
	}
}

const relations = {
	equal: 'should equal', strictEqual: 'should equal', deepEqual: 'should equal', deepStrictEqual: 'should equal',
	notEqual: 'should not equal', notStrictEqual: 'should not equal', notDeepEqual: 'should not equal', notDeepStrictEqual: 'should not equal',
	match: 'should match', doesNotMatch: 'should not match',
};
const thrown = { throws: 'should throw', rejects: 'should fail', doesNotThrow: 'should not throw', doesNotReject: 'should not fail' };

/** The condition in words: "timers.length should equal 1". */
function describe(name, args, code) {
	const part = i => shorten(code?.[i] ?? show(args[i]));
	if (name === 'fail') return 'this line must never be reached';
	if (relations[name]) return `${part(0)} ${relations[name]} ${part(1)}`;
	if (thrown[name]) return `${part(0)} ${thrown[name]}${args.length > 1 && typeof args[1] !== 'string' ? ` ${part(1)}` : ''}`;
	return `${part(0)} should be true`;
}

/** Report one finished check. Tests that collect their own results use this too. */
function report(ok, name, detail = '') {
	if (ok) passed++;
	else failed++;
	say(`    ${ok ? '✓ PASS' : '✗ FAIL'}${name ? `: ${name}` : ''}${detail ? ` — ${detail}` : ''}`);
}

function announce(name, args) {
	const site = callSite();
	const code = site && argumentsAt(site);
	const where = site ? `${path.basename(site.file)}:${site.line}` : file;
	const at = relations[name] || (thrown[name] && args.length > 2) ? 2 : 1;
	const message = name === 'fail' ? args[0] : typeof args[at] === 'string' ? args[at] : '';
	if (site) introduce(site);
	const condition = describe(name, args, code);
	if (message) say(`  → Testing: ${shorten(oneLine(String(message)))}\n      check: ${condition}  (${where})`);
	else say(`  → Testing: ${condition}  (${where})`);
}

function failure(name, args, error) {
	if (relations[name]) return `expected ${show(args[1], 2000)}, got ${show(args[0], 2000)}`;
	return shorten(String(error?.message ?? error), 2000);
}
function success(name, args) {
	if (name === 'match') return 'it matches';
	if (name === 'doesNotMatch') return 'it does not match';
	if (thrown[name]) return thrown[name].replace('should not throw', 'nothing was thrown').replace('should not fail', 'it did not fail').replace('should throw', 'it threw').replace('should fail', 'it failed as it should');
	// A match or a function that must exist can be long, and its text says nothing here.
	if (name === 'ok' && args[0] !== null && typeof args[0] === 'object') return 'it is there';
	return `got ${show(args[0])}`;
}

function wrap(name, real) {
	return function (...args) {
		announce(name, args);
		const expects = name === 'throws';
		const done = result => { report(true, '', success(name, args)); return result; };
		const broke = error => {
			if (expectingThrow > (expects ? 1 : 0)) say('    · this threw, inside a check that expects an error');
			else report(false, '', failure(name, args, error));
			throw error;
		};
		if (expects) expectingThrow++;
		try {
			const result = real.apply(realAssert, args);
			return name === 'rejects' || name === 'doesNotReject' ? result.then(done, broke) : done(result);
		} catch (error) {
			return broke(error);
		} finally {
			if (expects) expectingThrow--;
		}
	};
}

const assert = wrap('ok', realAssert.ok);
for (const [name, value] of Object.entries(realAssert)) {
	assert[name] = typeof value === 'function' && /^[a-z]/.test(name) && name !== 'strict' ? wrap(name, value) : value;
}
assert.strict = assert;

/** node:test's test(), which also says when each test starts and how it ended. */
function test(...args) {
	const body = args.findIndex(arg => typeof arg === 'function');
	const title = typeof args[0] === 'string' ? args[0] : 'unnamed test';
	if (body >= 0) {
		const run = args[body];
		args[body] = async function (...inner) {
			say(`\n▶ Starting: ${title}`);
			const before = passed;
			const failedBefore = failed;
			try {
				await run.apply(this, inner);
				say(`✓ PASSED: ${title} (${passed - before} checks)`);
			} catch (error) {
				if (failed === failedBefore) failed++; // it failed outside an assertion
				say(`✗ FAILED: ${title} — ${shorten(String(error?.message ?? error), 2000)}`);
				throw error;
			}
		};
	}
	return nodeTest(...args);
}
Object.assign(test, nodeTest);

/** The comment at the top of the test file says what the file is about. */
function about() {
	if (!process.argv[1]) return '';
	const text = fs.readFileSync(process.argv[1], 'utf8').replace(/^#!.*\n/, '');
	const comment = text.match(/^\s*(\/\*[^]*?\*\/|(?:\/\/.*\n)+)/);
	return comment ? oneLine(comment[0].replace(/^\s*\/\/|\/\*+|\*\/|^\s*\*/gm, '').replace(/Run with:.*$/gm, '')) : '';
}
say(`━━ ${file}${about() ? `\n   ${about()}` : ''}\n`);
process.on('exit', code => {
	if (failed && !code) process.exitCode = 1;
	const early = code && !failed ? '. The test stopped early because of an error' : '';
	say(`\n━━ ${file} finished: ${passed} checks passed, ${failed} failed${early}`);
});

module.exports = { assert, test, report, say };
