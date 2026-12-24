const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const { test } = require('node:test');

const source = fs.readFileSync(path.join(__dirname,
	'../source/community.applications/usr/local/emhttp/plugins/community.applications/Apps.page'), 'utf8');
const block = source.match(/function showReadme\([^)]*\) \{[\s\S]*?\n\}/);
assert.ok(block, 'README popup function exists');
const plugin = path.join(__dirname, '../source/community.applications/usr/local/emhttp/plugins/community.applications');
const paths = fs.readFileSync(path.join(plugin, 'include/paths.php'), 'utf8');
const placeholder = fs.readFileSync(path.join(plugin, 'skins/Narrow/skin.html'), 'utf8').match(/<section class='ReadmeSection' id='caReadmeContent'.*/)[0];
const clickSource = fs.readFileSync(path.join(__dirname,
	'../source/community.applications/usr/local/emhttp/plugins/community.applications/javascript/clickHandlers.js'), 'utf8');

function openReadme(sourceAttrs, viaSidebar = false) {
	const calls = { links: [], loaded: [], closed: 0, credits: 0 };
	let popupOptions;
	let clickHandler;
	let startHandler;
	let sidebarClick;
	const sidebarLink = {};
	// The Info placeholder's own attributes, as skin.html and paths.php set them.
	const sectionAttrs = {};
	for (const [, name, key] of placeholder.matchAll(/(data-readme-(?:web-)?url)='<\?=htmlspecialchars\(CA_PATHS\["(\w+)"\]/g)) {
		sectionAttrs[name] = paths.match(new RegExp(`'${key}'\\s*=> "([^"]+)"`))[1];
	}
	const body = { text(value) { calls.loading = value; return this; } };
	const section = {
		attr(name, value) {
			if (arguments.length === 1) return sectionAttrs[name];
			sectionAttrs[name] = value;
			return this;
		},
		removeAttr(name) { delete sectionAttrs[name]; return this; },
		find(selector) { assert.equal(selector, '.ca_readme_body'); return body; },
	};
	const content = {
		find(selector) { assert.equal(selector, '.ReadmeSection'); return section; },
		append(link) { calls.links.push(link); return this; },
	};
	function element(html) {
		const attrs = {};
		return {
			html,
			attrs,
			attr(name, value) { attrs[name] = value; return this; },
			append(child) { this.child = child; return this; },
		};
	}
	function $(arg) {
		if (arg === '#caReadme') return { children: () => ({ clone: () => content }) };
		if (arg === 'body') return { on(event, selector, handler) {
			assert.equal(event, 'click');
			assert.equal(selector, '.caViewReadme');
			sidebarClick = handler;
		} };
		if (typeof arg === 'string' && arg.startsWith('<')) return element(arg);
		if (arg === sidebarLink) return { closest(selector) {
			assert.equal(selector, '.ReadmeSection');
			return source;
		} };
		return { closest: () => ({ length: arg.inside ? 1 : 0 }) };
	}
	$.magnificPopup = { open(options) {
		popupOptions = options;
		function surface() { return {
			0: {
				addEventListener(name, handler) {
					if (name === 'click') clickHandler = handler;
					if (name === 'mousedown') startHandler = handler;
				},
				removeEventListener(name, handler) {
					if (name === 'click' && clickHandler === handler) calls.clickCleanup = true;
				},
			},
		}; }
		const popup = { content, wrap: surface(), bgOverlay: surface(), close() { calls.closed++; } };
		options.callbacks.open.call(popup);
		calls.afterClose = () => options.callbacks.afterClose.call(popup);
	} };
	const context = {
		$,
		tr: value => value,
		caIsPublicHttpUrlJs: url => /^https:\/\/(?:github|raw\.githubusercontent)\.com\//.test(url),
		caMfpRenderThumbsStrip() {},
		caLoadSidebarReadmeSections(value) { calls.loaded.push(value); },
		showCredits() { calls.credits++; },
	};
	vm.runInNewContext(block[0], context);
	const source = sourceAttrs && { length: 1, attr: name => sourceAttrs[name] };
	if (viaSidebar) {
		const registration = clickSource.match(/\$\("body"\)\.on\("click", "\.caViewReadme", function\(e\) \{[\s\S]*?\n\t\}\);/);
		assert.ok(registration, 'sidebar View ReadMe click handler exists');
		vm.runInNewContext(registration[0], context);
		assert.equal(typeof sidebarClick, 'function');
		sidebarClick.call(sidebarLink, {
			preventDefault() { calls.sidebarPrevented = true; },
			stopPropagation() { calls.sidebarStopped = true; },
		});
	} else {
		context.showReadme(source);
	}
	return { calls, popupOptions, clickHandler, startHandler, sectionAttrs };
}

test('sidebar View ReadMe click opens through the shared loader and offers its original URL', () => {
	const web = 'https://github.com/example/app/blob/main/README.md';
	const result = openReadme({
		'data-readme-url': 'https://raw.githubusercontent.com/example/app/main/README.md',
		'data-readme-url-fallback': '',
		'data-readme-web-url': web,
		'data-readme-repo': 'example',
		'data-readme-app': 'app',
	}, true);
	assert.equal(result.calls.sidebarPrevented, true);
	assert.equal(result.calls.sidebarStopped, true);
	assert.equal(result.calls.loaded.length, 1);
	assert.equal(result.calls.loaded[0], result.popupOptions.items.src);
	assert.equal(result.calls.links.length, 1);
	assert.equal(result.calls.links[0].attrs.href, web);
	assert.match(result.calls.links[0].html, /target="_blank"/);
	assert.equal(result.sectionAttrs['data-readme-url'], 'https://raw.githubusercontent.com/example/app/main/README.md');
	result.calls.afterClose();
	assert.equal(result.calls.credits, 0);
	assert.equal(result.calls.clickCleanup, true);
});

test('Info walkthrough loads the raw README but links to its GitHub page', () => {
	const { calls, sectionAttrs } = openReadme();
	assert.equal(calls.loaded.length, 1);
	assert.equal(sectionAttrs['data-readme-url'], 'https://raw.githubusercontent.com/unraid/community.applications/next/README.md');
	assert.equal(calls.links.length, 1);
	assert.equal(calls.links[0].attrs.href, 'https://github.com/unraid/community.applications/blob/next/README.md');
});

test('README links bubble, outside presses close, and selection drags stay open', () => {
	const { calls, clickHandler, startHandler, popupOptions } = openReadme();
	const event = inside => ({
		target: { inside },
		stopImmediatePropagation() { calls.stopped = (calls.stopped || 0) + 1; },
		preventDefault() { calls.prevented = (calls.prevented || 0) + 1; },
	});
	assert.equal(popupOptions.closeOnBgClick, false);
	clickHandler(event(true));
	assert.equal(calls.stopped || 0, 0);
	assert.equal(calls.closed, 0);
	startHandler(event(true));
	clickHandler(event(false));
	assert.equal(calls.stopped, 1);
	assert.equal(calls.prevented, 1);
	assert.equal(calls.closed, 0);
	startHandler(event(false));
	clickHandler(event(false));
	assert.equal(calls.closed, 1);
});
