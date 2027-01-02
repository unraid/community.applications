const { assert } = require('./chatty.cjs');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const { test } = require('./chatty.cjs');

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
const publicUrl = vm.runInNewContext(`(${functionSource('caIsPublicHttpUrlJs')})`, {
	URL,
	window: { location: { hostname: 'nas.example.com' }, caServerHosts: ['nas.example.net', '2606:4700::99'] },
});
const githubImage = vm.runInNewContext(`(${functionSource('caGithubImageUrl')})`, { URL });
const checkSource = functionSource('caCheckReadmeUrls');
const sanitizerSource = functionSource('caSanitizeReadme') + '\n' + functionSource('caSanitizeRenderedHtml');

function sanitizerHarness({ marked, purify, nodes = [] }) {
	const container = { innerHTML: '' };
	const calls = { errors: [] };
	function $(value) {
		if (value === container) {
			return {
				find(tag) {
					return { not() { return { each(fn) { nodes.filter(node => node.tag !== 'img' && (node.attrs.src || node.attrs.poster)).forEach(node => fn.call(node)); } }; }, each(fn) { nodes.filter(node => !node.removed && node.tag === tag).forEach(node => fn.call(node)); } };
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
			replaceWith(children) { value.unwrapped = true; assert.equal(children, value.children, 'an unwrapped link keeps its contents'); },
			addClass(name) { value.attrs.class = name; return this; },
			removeAttr(name) { delete value.attrs[name]; },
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
		caGithubImageUrl: githubImage,
		// Inert, unlike an element of the live page, so nothing loads early.
		DOMParser: class { parseFromString(html) { container.innerHTML = html; return { body: container }; } },
		console: { error(...args) { calls.errors.push(args); } },
	};
	vm.runInNewContext(checkSource + sanitizerSource, context);
	return { render: context.caSanitizeReadme, check: context.caCheckReadmeUrls, calls };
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
	assert.equal(render(raw), '<p>safe text</p>', 'the safe text is returned');
	assert.equal(markdownInput, 'alert(1)VisitFrameTextcode', 'only the text of the raw HTML reaches the Markdown renderer');
	assert.doesNotMatch(markdownInput, /<|>|onclick|onerror|onload|onmouseover|src=|style=/i, 'no tag or event attribute is left in the Markdown');
	assert.equal(calls.errors.length, 0, 'stripping the HTML logs no error');
});

test('HTML created by Markdown reaches DOMPurify and only its result is returned', () => {
	const rendered = '<img src="x" onerror="alert(1)"><script>alert(2)</script>';
	let seenHtml;
	let seenOptions;
	const { render } = sanitizerHarness({
		marked() { return rendered; },
		purify(html, options) { seenHtml = html; seenOptions = options; return '<p>sanitized</p>'; },
	});
	assert.equal(render('&lt;img src=x onerror=alert(1)&gt;'), '<p>sanitized</p>', 'only the sanitized HTML is returned');
	assert.equal(seenHtml, rendered, 'the sanitizer gets exactly what Markdown produced');
	assert.equal(seenOptions.USE_PROFILES.html, true, 'only HTML is allowed, no SVG or MathML');
	assert.equal(seenOptions.ALLOWED_URI_REGEXP.test('https://example.com/'), true, 'https links are allowed');
	assert.equal(seenOptions.ALLOWED_URI_REGEXP.test('javascript:alert(1)'), false, 'javascript links are not allowed');
	assert.equal(seenOptions.ALLOWED_URI_REGEXP.test('data:text/html,hello'), false, 'data links are not allowed');
});

test('README URL gate rejects executable schemes and local destinations', () => {
	for (const url of [
		'javascript:alert(1)', 'JaVaScRiPt:alert(1)', 'data:text/html,hello', 'vbscript:msgbox(1)',
		'file:///etc/passwd', '/relative/path', '//example.com/path', 'https://localhost/',
		'http://127.0.0.1/', 'http://192.168.1.1/', 'http://10.0.0.1/',
		'http://169.254.1.1/', 'http://2130706433/', 'http://0x7f000001/',
		'http://router.local/', 'http://router.internal/', 'http://[::1]/',
		'http://tower/', 'http://tower.local./', 'https://nas.example.com/', 'https://nas.example.net./', 'http://[2606:4700::99]/',
		`https://192-168-1-5.${'a1'.repeat(20)}.myunraid.net/`, 'https://nas.tail1234.ts.net/',
	]) assert.equal(publicUrl(url), false, `${url} is refused`);
	for (const url of ['https://linuxserver.io/', 'https://connect.myunraid.net/', 'https://docs.unraid.net/', 'https://[2606:4700::1]/'])
		assert.equal(publicUrl(url), true, `${url} is allowed`);
});

test('post-walk unwraps unsafe links, removes unsafe images, and hardens public URLs', () => {
	const safeLink = node('a', { href: 'https://linuxserver.io/' });
	const scriptLink = node('a', { href: 'javascript:alert(1)' });
	const localLink = node('a', { href: 'http://192.168.1.1/' });
	const safeImage = node('img', { src: 'https://github.com/o/r/blob/main/image.png?raw=true' });
	const offsiteImage = node('img', { src: 'https://example.com/image.png' });
	const dataImage = node('img', { src: 'data:image/svg+xml,x' });
	const localImage = node('img', { src: 'http://localhost/icon.png' });
	const { render } = sanitizerHarness({
		marked() { return '<p>Markdown output</p>'; },
		purify(html) { return html; },
		nodes: [safeLink, scriptLink, localLink, safeImage, offsiteImage, dataImage, localImage],
	});
	render('README');
	assert.equal(safeLink.attrs.target, '_blank', 'a public link opens in a new tab');
	assert.equal(safeLink.attrs.rel, 'noopener noreferrer', 'a public link gets neither the opener nor the referrer');
	assert.equal(scriptLink.unwrapped, true, 'a javascript link is reduced to its text');
	assert.equal(localLink.unwrapped, true, 'a link to the local network is reduced to its text');
	assert.equal(safeImage.attrs.referrerpolicy, 'no-referrer', 'a GitHub picture does not send the page address');
	assert.equal(safeImage.attrs.src, 'https://raw.githubusercontent.com/o/r/main/image.png', 'a GitHub picture loads from the raw address');
	assert.equal(safeImage.attrs.class, 'caReadmeImage', 'removed, not replaced, when it fails to load');
	assert.equal(offsiteImage.removed, true, 'a picture from another site is removed');
	assert.equal(dataImage.removed, true, 'a picture with embedded data is removed');
	assert.equal(localImage.removed, true, 'a picture from the local network is removed');
});

test('sidebar pictures must be files GitHub serves itself', () => {
	const raw = 'https://raw.githubusercontent.com/o/r/main/a.png';
	for (const [url, expected] of [
		[raw, raw],
		['https://github.com/o/r/blob/main/a.png?raw=true', raw],
		['https://github.com/o/r/raw/main/a.png', raw],
		['https://user-images.githubusercontent.com/1/a.png', 'https://user-images.githubusercontent.com/1/a.png'],
		['https://github.com/user-attachments/assets/0a1b-2c', 'https://github.com/user-attachments/assets/0a1b-2c'],
		['https://github.com/o/r/assets/123/0a1b-2c', 'https://github.com/o/r/assets/123/0a1b-2c'],
	]) assert.equal(githubImage(url), expected, `the picture ${url} is allowed`);
	for (const url of [
		'http://raw.githubusercontent.com/o/r/main/a.png', 'https://o.github.io/a.png', 'https://example.com/a.png',
		'https://github.com/login/oauth/authorize?redirect_uri=x', 'https://github.com/user-attachments/assets/%2e%2e/%2e%2e/login',
		'https://raw.githubusercontent.com.evil.example/a', 'https://evilgithubusercontent.com/a',
		'https://raw.githubusercontent.com@evil.example/a', 'https://raw.githubusercontent.com:8443/a', 'data:image/png;base64,AA',
	]) assert.equal(githubImage(url), '', `the picture ${url} is refused`);
});

test('video and posters are checked too', () => {
	const video = node('video', { poster: 'http://tower/x', src: 'https://example.com/a.mp4' });
	const local = node('source', { src: 'http://tower/a.mp4' });
	sanitizerHarness({ nodes: [video, local] }).check('');
	assert.deepEqual(video.attrs, { src: 'https://example.com/a.mp4' }, 'the poster from the local network is dropped, and the public video stays');
	assert.deepEqual(local.attrs, {}, 'the source from the local network is dropped');
});

test('the frame sanitizer drops everything else that can load a URL', () => {
	const frame = functionSource('caCleanReadmeForFrame');
	assert.match(frame, /USE_PROFILES: \{ html: true \}/, 'the frame allows only HTML, no SVG or MathML');
	const forbidden = frame.match(/FORBID_ATTR: \[([^\]]*)\]/)[1];
	const tags = frame.match(/FORBID_TAGS: \[([^\]]*)\]/)[1];
	for (const name of ['map', 'area', 'form', 'style']) assert.ok(tags.includes(`"${name}"`), `the frame removes the ${name} tag`);
	for (const name of ['style', 'srcset', 'background']) assert.ok(forbidden.includes(`"${name}"`), `the frame removes the ${name} attribute`);
});

test('README frame stays cut off from the page', () => {
	const frame = functionSource('caShowReadmeFrame');
	const sandbox = frame.match(/attr\("sandbox", "([^"]*)"\)/);
	assert.ok(sandbox, 'frame is sandboxed');
	assert.equal(sandbox[1], 'allow-scripts', 'allow-same-origin would let the frame into the CA page');
	const page = functionSource('caBuildReadmePage');
	assert.match(page, /default-src 'none'; img-src https:; media-src https:; style-src 'unsafe-inline'; script-src 'nonce-" \+ nonce \+ "';/, 'the frame may only load https pictures and media, and run its own script');
	assert.match(frame, /crypto\.getRandomValues/, 'the key of the frame is random');
	assert.equal(page.match(/<script/g).length, 1, 'the frame has a single script');
});

function readmeFrame() {
	const calls = { clicked: [], closed: 0 };
	const contentWindow = {};
	let receive;
	let alertOpen = false;
	const chain = extra => Object.assign({ attr() { return this; }, empty() { return this; }, append() { return this; } }, extra);
	const link = chain({ 0: { click() { calls.clicked.push(link.href); } }, attr(name, value) { link.href = value; return this; } });
	const section = chain({ 0: {}, closest: () => [{}], find: () => chain({}) });
	const context = {
		window: {
			getComputedStyle: () => ({ getPropertyValue: () => '' }),
			crypto: { getRandomValues: bytes => bytes.fill(1) },
		},
		$(value) {
			if (value === context.window) return { off() { return this; }, on(name, handler) { receive = handler; } };
			if (value === '.showSweetAlert') return { length: alertOpen ? 1 : 0 };
			return value.startsWith('<iframe') ? chain({ 0: { contentWindow } }) : link;
		},
		caColorToRgb: () => [0, 0, 0],
		caBuildReadmePage: () => '<html></html>',
		caIsPublicHttpUrlJs: publicUrl,
		tr: value => value,
	};
	context.$.magnificPopup = { close() { calls.closed++; } };
	vm.runInNewContext(functionSource('caShowReadmeFrame'), context);
	assert.equal(context.caShowReadmeFrame(section, '', ''), true, 'the README frame is created');
	return { calls, setAlert(value) { alertOpen = value; },
		send(data, source = contentWindow, caReadme = '01'.repeat(16)) {
			receive({ originalEvent: { data: data && typeof data === 'object' ? { caReadme, ...data } : data, source } });
		} };
}

test('README links and ESC reach the page, and nothing else does', () => {
	const { calls, send, setAlert } = readmeFrame();
	send({ link: 'https://linuxserver.io/' });
	assert.deepEqual(calls.clicked, ['https://linuxserver.io/'], 'a public link from the README is followed');
	for (const url of ['http://tower/', 'javascript:alert(1)', 'https://nas.example.com/', 5]) send({ link: url });
	send({ link: 'https://linuxserver.io/' }, {});
	send({ escape: true }, {});
	send({ link: 'https://linuxserver.io/' }, undefined, 'guess');
	send({ escape: true }, undefined, 'guess');
	for (const data of [null, 'x', {}, { escape: 'yes' }]) send(data);
	assert.equal(calls.clicked.length, 1, 'unsafe links and messages from elsewhere follow nothing more');
	assert.equal(calls.closed, 0, 'unsafe messages do not close the popup');
	setAlert(true);
	send({ escape: true });
	assert.equal(calls.closed, 0, 'an open warning keeps the popup');
	setAlert(false);
	send({ escape: true });
	assert.equal(calls.closed, 1, 'ESC closes the popup');
});

const pageSource = fs.readFileSync(path.join(__dirname,
	'../source/community.applications/usr/local/emhttp/plugins/community.applications/Apps.page'), 'utf8');
const loaderMatch = pageSource.match(/function caLoadSidebarReadmeSections\(\$scope\) \{[\s\S]*?\n\}/);
assert.ok(loaderMatch, 'shared sidebar and popup README loader exists');

async function loadReadme(inPopup, { fetchFails = false, auto = false } = {}) {
	const raw = '<img src=x onerror="alert(1)">**README**';
	const calls = { posts: [], sanitizer: [], frames: [], html: [], hidden: false };
	const attrs = {
		'data-readme-url': 'https://raw.githubusercontent.com/example/app/main/README.md',
		'data-readme-repo': 'example',
		'data-readme-app': 'app',
		'data-readme-expanded': '1',
		'data-readme-auto': auto ? '1' : undefined,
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
			if (selector === '.ca_readme_body img') return { on() {} };
			assert.equal(selector, '.ca_readme_body', 'the README body of the section is used');
			return body;
		},
		closest(selector) { assert.equal(selector, 'html', 'the loader checks that the section is still in the page'); return { length: 1 }; },
		hide() { calls.hidden = true; },
	};
	const sections = { length: 1, each(fn) { fn.call(section); } };
	const root = { find(selector) {
		assert.equal(selector, '.ReadmeSection[data-readme-url]', 'the loader looks for sections with a README address');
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
			done(fn) { fn(fetchFails ? { ok: false } : { ok: true, content: raw }); return this; },
			fail() { return this; },
		};
	};
	const context = {
		$,
		execURL: '/exec',
		caIsPublicHttpUrlJs: publicUrl,
		caSanitizeReadme(value, sourceUrl) { calls.sanitizer.push(value); calls.sourceUrl = sourceUrl; return '<p>sanitized README</p>'; },
		caLinkReadmeHeadings(target, sourceUrl) { calls.linked = target === section && sourceUrl === attrs['data-readme-url'] && calls.html.length === 1; },
		caShowReadmeFrame(target, value, sourceUrl) { calls.frames.push(value); calls.sourceUrl = sourceUrl; return true; },
		caInitSidebarReadmore() { assert.fail('expanded README should not collapse'); },
	};
	vm.runInNewContext(loaderMatch[0], context);
	context.caLoadSidebarReadmeSections(inPopup ? root : undefined);
	await new Promise(resolve => setImmediate(resolve));
	return { calls, raw };
}

for (const inPopup of [false, true]) {
	test(inPopup ? 'popup fetch shows the README only inside the frame' : 'sidebar fetch passes README through the sanitizer before painting', async () => {
		const { calls, raw } = await loadReadme(inPopup);
		assert.equal(calls.posts.length, 1, 'the README is requested once');
		assert.equal(calls.posts[0].params.action, 'caFetchSidebarSource', 'the server is asked for a sidebar source');
		assert.equal(calls.posts[0].params.kind, 'readme', 'the server is asked for the README');
		assert.deepEqual(calls.sanitizer, inPopup ? [] : [raw], `${inPopup ? 'the popup does not sanitize in the page' : 'the sidebar sanitizes the raw README'}`);
		assert.deepEqual(calls.frames, inPopup ? [raw] : [], `${inPopup ? 'the popup passes the raw README to the frame' : 'the sidebar uses no frame'}`);
		assert.equal(calls.sourceUrl, calls.posts[0].params.url, 'the address of the README is used to resolve its links');
		assert.deepEqual(calls.html, inPopup ? [] : ['<p>sanitized README</p>'], `${inPopup ? 'the popup writes nothing into the page itself' : 'the sidebar shows only the sanitized README'}`);
		assert.equal(calls.linked, inPopup ? undefined : true, `${inPopup ? 'the popup keeps its own links' : 'links to headings are set up after the README is drawn'}`);
		assert.equal(calls.hidden, false, 'the section stays visible');
	});
}

test('a README that cannot be downloaded hides the README section', async () => {
	const { calls } = await loadReadme(false, { fetchFails: true });
	assert.equal(calls.posts.length, 1, 'the failed download is not repeated');
	assert.equal(calls.hidden, true, 'the section is hidden when the download failed');
	assert.deepEqual(calls.html, [], 'nothing is drawn when the download failed');
});

test('an app without any README shows no README section', async () => {
	const { calls } = await loadReadme(false, { auto: true, fetchFails: true });
	assert.equal(calls.hidden, true, 'the section is hidden when the app has no README');
});
