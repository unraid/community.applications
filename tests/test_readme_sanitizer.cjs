const { assert } = require('./chatty.cjs');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const { test } = require('./chatty.cjs');

const source = fs.readFileSync(path.join(__dirname,
	'../source/community.applications/usr/local/emhttp/plugins/community.applications/javascript/helpers.js'), 'utf8');
const functions = ['caSanitizeReadme', 'caSanitizeRenderedHtml'].map(name => source.match(new RegExp(`function ${name}\\([^)]*\\) \\{[\\s\\S]*?\\n\\}`)));
assert.ok(functions.every(Boolean), 'README sanitizer exists');
const block = [functions.join('\n')];

// Exercise the production control flow with benign text. These doubles do not
// validate marked, DOMPurify, or the browser's DOM implementation.
function harness(overrides = {}) {
	const calls = { marked: [], sanitize: [], errors: [], dom: 0 };
	const window = {
		marked(text, options) {
			calls.marked.push({ text, options });
			return '<p>rendered text</p>';
		},
		DOMPurify: {
			isSupported: true,
			sanitize(html, options) {
				calls.sanitize.push({ html, options });
				return '<p>sanitized text</p>';
			},
		},
		...overrides,
	};
	const context = {
		window,
		console: { error: (...args) => calls.errors.push(args) },
		stripTags: text => text,
		caEscapeAttr: text => text, // Supports comparison with the base fallback.
		caCheckReadmeUrls(html) { calls.dom++; return { innerHTML: html }; },
		$: () => ({ find: () => ({ each() {} }) }),
	};
	vm.runInNewContext(block[0], context);
	return { render: context.caSanitizeReadme, calls, window };
}

for (const [name, overrides] of [
	['missing renderer', { marked: undefined }],
	['non-callable renderer', { marked: {} }],
	['missing sanitizer', { DOMPurify: undefined }],
	['null sanitizer', { DOMPurify: null }],
	['missing sanitize method', { DOMPurify: { isSupported: true } }],
	['unsupported sanitizer', { DOMPurify: { isSupported: false, sanitize() { assert.fail('must not sanitize'); } } }],
	['missing support flag', { DOMPurify: { sanitize() { assert.fail('must not sanitize'); } } }],
	['non-boolean support flag', { DOMPurify: { isSupported: 'true', sanitize() { assert.fail('must not sanitize'); } } }],
]) {
	test(name + ' returns no content and logs the failure', () => {
		const { render, calls } = harness(overrides);
		assert.equal(render('hello'), '', `${name}: nothing is shown`);
		assert.equal(calls.errors.length, 1, `${name}: one error is logged`);
		assert.match(calls.errors[0][0], /unavailable or unsupported/, `${name}: the error says the library cannot be used`);
		assert.equal(calls.marked.length, 0, `${name}: the Markdown is not rendered`);
		assert.equal(calls.sanitize.length, 0, `${name}: nothing is passed to the sanitizer`);
		assert.equal(calls.dom, 0, `${name}: no HTML is parsed`);
	});
}

test('renderer exception returns no content and logs the original error', () => {
	const error = new Error('test renderer failure');
	const { render, calls } = harness({ marked() { throw error; } });
	assert.equal(render('hello'), '', 'nothing is shown when rendering fails');
	assert.equal(calls.errors.length, 1, 'one error is logged when rendering fails');
	assert.match(calls.errors[0][0], /Markdown rendering failed/, 'the error says that rendering failed');
	assert.equal(calls.errors[0][1], error, 'the original error is logged with it');
	assert.equal(calls.sanitize.length, 0, 'nothing is passed to the sanitizer when rendering failed');
	assert.equal(calls.dom, 0, 'no HTML is parsed when rendering failed');
});

test('supported rendering returns sanitizer output, not raw renderer output', () => {
	const { render, calls } = harness();
	assert.equal(render('hello'), '<p>sanitized text</p>', 'only the sanitized text is returned');
	assert.equal(calls.marked.length, 1, 'the Markdown is rendered once');
	assert.equal(calls.marked[0].text, 'hello', 'the renderer gets the README text');
	assert.equal(calls.sanitize.length, 1, 'the sanitizer runs once');
	assert.equal(calls.sanitize[0].html, '<p>rendered text</p>', 'the sanitizer gets the rendered HTML');
	assert.equal(calls.sanitize[0].options.USE_PROFILES.html, true, 'only HTML is allowed, no SVG or MathML');
	// CA's delegated click handlers match classes and read data attributes.
	for (const name of ['class', 'id', 'name', 'style']) assert.ok(calls.sanitize[0].options.FORBID_ATTR.includes(name), `the ${name} attribute is removed`);
	// Release notes are HTML, so these would restyle the page, pose as a login form or skip the picture checks.
	for (const name of ['srcset', 'background', 'autoplay']) assert.ok(calls.sanitize[0].options.FORBID_ATTR.includes(name), `the ${name} attribute is removed`);
	for (const name of ['style', 'form', 'input', 'button', 'picture']) assert.ok(calls.sanitize[0].options.FORBID_TAGS.includes(name), `the ${name} tag is removed`);
	assert.equal(calls.sanitize[0].options.ALLOW_DATA_ATTR, false, 'data attributes are not allowed');
	assert.equal(calls.dom, 1, 'the links and pictures are checked once');
	assert.equal(calls.errors.length, 0, 'a good README logs no error');
});

test('video and audio only load from GitHub, and can be played', () => {
	const ok = 'https://github.com/user-attachments/assets/1';
	const media = [{ src: ok, poster: 'https://evil.test/p' }, { src: 'https://evil.test/v' }];
	const removed = [];
	const wrap = node => ({
		attr(name, value) { if (value === undefined) return node[name]; node[name] = value; return this; },
		removeAttr(name) { delete node[name]; return this; },
		remove() { removed.push(node); },
		find: selector => selector
			? { length: 0, each(callback) { if (/poster|video/.test(selector)) media.forEach(item => callback.call(item)); } }
			: null,
	});
	const context = {
		window: harness().window,
		caCheckReadmeUrls: html => ({ innerHTML: html }),
		caGithubImageUrl: url => url.startsWith('https://github.com/') ? url : '',
		$: wrap,
	};
	vm.runInNewContext(block[0], context);
	context.caSanitizeRenderedHtml('<video></video>');
	assert.deepEqual(media[0], { src: ok, controls: '' }, 'a video from GitHub keeps its address, loses its poster and gets controls');
	assert.deepEqual(removed, [media[1]], 'a video from elsewhere is removed');
	assert.equal(media[1].src, undefined, 'the address of the removed video is cleared, so it cannot load');
});

test('successful empty sanitization is not reported as a rendering failure', () => {
	const { render, calls, window } = harness();
	window.DOMPurify.sanitize = () => '';
	assert.equal(render('hello'), '', 'a README that is empty after sanitizing shows nothing');
	assert.equal(calls.marked.length, 1, 'the README was still rendered');
	assert.equal(calls.dom, 1, 'the README was still checked');
	assert.equal(calls.errors.length, 0, 'an empty result is not logged as an error');
});

test('empty and non-string input bypass dependencies without logging errors', () => {
	const { render, calls } = harness({ marked: undefined, DOMPurify: undefined });
	for (const input of ['', null, undefined, 42, {}]) assert.equal(render(input), '', `${typeof input} input ${JSON.stringify(input)} shows nothing`);
	assert.equal(calls.errors.length, 0, 'empty input logs no error');
	assert.equal(calls.dom, 0, 'empty input parses no HTML');
});

test('relative URLs are resolved between rendering and sanitizing', () => {
	const { render, calls, window } = harness();
	const context = {
		window,
		stripTags: text => text,
		caResolveReadmeUrls: (html, url) => `${html}|${url}`,
		caCheckReadmeUrls: html => ({ innerHTML: html }),
		$: () => ({ find: () => ({ each() {} }) }),
	};
	vm.runInNewContext(block[0], context);
	context.caSanitizeReadme('hello', 'source');
	assert.equal(calls.sanitize[0].html, '<p>rendered text</p>|source', 'the addresses are resolved before the sanitizer runs');
	render('hello');
	assert.equal(calls.sanitize[1].html, '<p>rendered text</p>', 'without an address the HTML is not changed');
});
