const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const { test } = require('node:test');

const source = fs.readFileSync(path.join(__dirname,
	'../source/community.applications/usr/local/emhttp/plugins/community.applications/javascript/helpers.js'), 'utf8');

function functionSource(name) {
	const match = source.match(new RegExp(`function ${name}\\([^)]*\\) \\{[\\s\\S]*?\\n\\}`));
	assert.ok(match, `${name} exists`);
	return match[0];
}

// These tests exercise CA's own strip, URL, and DOM post-walk decisions. The
// marked and DOMPurify libraries are represented by doubles; their internals
// are not tested here.
const stripTags = vm.runInNewContext(`(${functionSource('stripTags')})`);
const publicUrl = vm.runInNewContext(`(${functionSource('caIsPublicHttpUrlJs')})`, { URL });
const sanitizerSource = functionSource('caSanitizeReadme');

function sanitizerHarness({ marked, purify, nodes = [] }) {
	const container = { innerHTML: '' };
	const calls = { errors: [] };
	function $(value) {
		if (value === container) {
			return {
				find(tag) {
					return { each(fn) { nodes.filter(node => node.tag === tag).forEach(node => fn.call(node)); } };
				},
			};
		}
		assert.ok(nodes.includes(value), 'only fixture nodes are wrapped');
		return {
			attr(name, data) {
				if (arguments.length === 1) return value.attrs[name];
				value.attrs[name] = data;
				return this;
			},
			contents() { return value.children; },
			replaceWith(children) { value.unwrapped = true; assert.equal(children, value.children); },
			remove() { value.removed = true; },
		};
	}
	const context = {
		window: {
			marked,
			DOMPurify: { isSupported: true, sanitize: purify },
		},
		stripTags,
		caIsPublicHttpUrlJs: publicUrl,
		$: $,
		document: { createElement(tag) { assert.equal(tag, 'div'); return container; } },
		console: { error(...args) { calls.errors.push(args); } },
	};
	vm.runInNewContext(sanitizerSource, context);
	return { render: context.caSanitizeReadme, calls };
}

function node(tag, attrs) {
	return { tag, attrs: { ...attrs }, children: [], unwrapped: false, removed: false };
}

test('raw HTML tags and event attributes are stripped before Markdown rendering', () => {
	let markdownInput;
	const { render, calls } = sanitizerHarness({
		marked(input) { markdownInput = input; return '<p>safe text</p>'; },
		purify(html) { return html; },
	});
	const raw = '<script>alert(1)</script><img src=x onerror="alert(2)">'
		+ '<a href="https://example.com" onclick="alert(3)">Visit</a>'
		+ '<iframe src="https://example.com">Frame</iframe>'
		+ '<svg onload="alert(4)"></svg>'
		+ '<div onclick="alert(5)"><span style="color:red">Text</span></div>'
		+ '<pre><code onmouseover="alert(6)">code</code></pre>';
	assert.equal(render(raw), '<p>safe text</p>');
	assert.equal(markdownInput, 'alert(1)VisitFrameTextcode');
	assert.doesNotMatch(markdownInput, /<|>|onclick|onerror|onload|onmouseover|src=|style=/i);
	assert.equal(calls.errors.length, 0);
});

test('HTML created by Markdown reaches DOMPurify and only its result is returned', () => {
	const rendered = '<img src="x" onerror="alert(1)"><script>alert(2)</script>';
	let seenHtml;
	let seenOptions;
	const { render } = sanitizerHarness({
		marked() { return rendered; },
		purify(html, options) { seenHtml = html; seenOptions = options; return '<p>sanitized</p>'; },
	});
	assert.equal(render('&lt;img src=x onerror=alert(1)&gt;'), '<p>sanitized</p>');
	assert.equal(seenHtml, rendered);
	assert.equal(seenOptions.USE_PROFILES.html, true);
	assert.equal(seenOptions.ALLOWED_URI_REGEXP.test('https://example.com/'), true);
	assert.equal(seenOptions.ALLOWED_URI_REGEXP.test('javascript:alert(1)'), false);
	assert.equal(seenOptions.ALLOWED_URI_REGEXP.test('data:text/html,hello'), false);
});

test('README URL gate rejects executable schemes and local destinations', () => {
	for (const url of [
		'javascript:alert(1)', 'JaVaScRiPt:alert(1)', 'data:text/html,hello', 'vbscript:msgbox(1)',
		'file:///etc/passwd', '/relative/path', '//example.com/path', 'https://localhost/',
		'http://127.0.0.1/', 'http://192.168.1.1/', 'http://10.0.0.1/',
		'http://169.254.1.1/', 'http://2130706433/', 'http://0x7f000001/',
		'http://router.local/', 'http://router.internal/', 'http://[::1]/',
	]) assert.equal(publicUrl(url), false, url);
	assert.equal(publicUrl('https://linuxserver.io/'), true);
});

test('post-walk unwraps unsafe links, removes unsafe images, and hardens public URLs', () => {
	const safeLink = node('a', { href: 'https://linuxserver.io/' });
	const scriptLink = node('a', { href: 'javascript:alert(1)' });
	const localLink = node('a', { href: 'http://192.168.1.1/' });
	const safeImage = node('img', { src: 'https://example.com/image.png' });
	const dataImage = node('img', { src: 'data:image/svg+xml,x' });
	const localImage = node('img', { src: 'http://localhost/icon.png' });
	const { render } = sanitizerHarness({
		marked() { return '<p>Markdown output</p>'; },
		purify(html) { return html; },
		nodes: [safeLink, scriptLink, localLink, safeImage, dataImage, localImage],
	});
	render('README');
	assert.equal(safeLink.attrs.target, '_blank');
	assert.equal(safeLink.attrs.rel, 'noopener noreferrer');
	assert.equal(scriptLink.unwrapped, true);
	assert.equal(localLink.unwrapped, true);
	assert.equal(safeImage.attrs.referrerpolicy, 'no-referrer');
	assert.equal(dataImage.removed, true);
	assert.equal(localImage.removed, true);
});

const pageSource = fs.readFileSync(path.join(__dirname,
	'../source/community.applications/usr/local/emhttp/plugins/community.applications/Apps.page'), 'utf8');
const loaderMatch = pageSource.match(/function caLoadSidebarReadmeSections\(\$scope\) \{[\s\S]*?\n\}/);
assert.ok(loaderMatch, 'shared sidebar and popup README loader exists');

async function loadReadme(inPopup, fetchFails = false, fallback = '') {
	const raw = '<img src=x onerror="alert(1)">**README**';
	const calls = { posts: [], sanitizer: [], html: [], hidden: false };
	const attrs = {
		'data-readme-url': 'https://raw.githubusercontent.com/example/app/main/README.md',
		'data-readme-url-fallback': fallback,
		'data-readme-repo': 'example',
		'data-readme-app': 'app',
		'data-readme-expanded': '1',
	};
	const flags = {};
	const body = {
		html(value) { calls.html.push(value); },
		empty() { calls.bodyEmptied = true; },
	};
	const section = {
		length: 1,
		data(name, value) {
			if (arguments.length === 1) return flags[name];
			flags[name] = value;
			return this;
		},
		attr(name) { return attrs[name]; },
		find(selector) {
			if (selector === '.caViewReadme') return { length: inPopup ? 0 : 1 };
			assert.equal(selector, '.ca_readme_body');
			return body;
		},
		closest(selector) { assert.equal(selector, 'html'); return { length: 1 }; },
		hide() { calls.hidden = true; },
	};
	const sections = { length: 1, each(fn) { fn.call(section); } };
	const root = { find(selector) {
		assert.equal(selector, '.ReadmeSection[data-readme-url]');
		return sections;
	} };
	function $(value) {
		if (value === section) return section;
		if (value === '#sidenavContent') return root;
		throw new Error('unexpected jQuery target');
	}
	$.post = (url, params) => {
		calls.posts.push({ url, params });
		return {
			done(fn) { fn(fetchFails || (fallback && params.url !== fallback) ? { ok: false } : { ok: true, content: raw }); return this; },
			fail() { return this; },
		};
	};
	const context = {
		$,
		execURL: '/exec',
		caIsPublicHttpUrlJs: publicUrl,
		caSanitizeReadme(value, sourceUrl) { calls.sanitizer.push(value); calls.sourceUrl = sourceUrl; return '<p>sanitized README</p>'; },
		caInitSidebarReadmore() { assert.fail('expanded README should not collapse'); },
	};
	vm.runInNewContext(loaderMatch[0], context);
	context.caLoadSidebarReadmeSections(inPopup ? root : undefined);
	await new Promise(resolve => setImmediate(resolve));
	return { calls, raw };
}

for (const inPopup of [false, true]) {
	test(`${inPopup ? 'popup' : 'sidebar'} fetch passes README through the sanitizer before painting`, async () => {
		const { calls, raw } = await loadReadme(inPopup);
		assert.equal(calls.posts.length, 1);
		assert.equal(calls.posts[0].params.action, 'caFetchSidebarSource');
		assert.equal(calls.posts[0].params.kind, 'readme');
		assert.equal(calls.sanitizer[0], raw);
		assert.equal(calls.sourceUrl, calls.posts[0].params.url);
		assert.deepEqual(calls.html, ['<p>sanitized README</p>']);
		assert.equal(calls.hidden, false);
	});
}

test('a README served by the fallback resolves against the fallback URL', async () => {
	const fallback = 'https://raw.githubusercontent.com/example/app/master/README.md';
	const { calls } = await loadReadme(false, false, fallback);
	assert.equal(calls.posts.length, 2);
	assert.equal(calls.sourceUrl, fallback);
});

test('failed sidebar preview keeps View ReadMe available for source navigation', async () => {
	const { calls } = await loadReadme(false, true);
	assert.equal(calls.posts.length, 1);
	assert.equal(calls.hidden, false);
	assert.equal(calls.bodyEmptied, true);
	assert.deepEqual(calls.html, []);
});
