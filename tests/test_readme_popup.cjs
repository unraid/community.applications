const { assert } = require('./chatty.cjs');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const { test } = require('./chatty.cjs');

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
		find(selector) { assert.equal(selector, '.ca_readme_body', 'the loading text goes into the README body'); return body; },
	};
	const content = {
		find(selector) { assert.equal(selector, '.ReadmeSection', 'the README section of the popup is used'); return section; },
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
			assert.equal(event, 'click', 'the button listens for clicks');
			assert.equal(selector, '.caViewReadme', 'only View ReadMe buttons are listened to');
			sidebarClick = handler;
		} };
		if (typeof arg === 'string' && arg.startsWith('<')) return element(arg);
		if (arg === sidebarLink) return { closest(selector) {
			assert.equal(selector, '.ReadmeSection', 'the button uses the README section it is in');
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
		calls.beforeClose = () => options.callbacks.beforeClose.call(popup);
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
		assert.equal(typeof sidebarClick, 'function', 'the View ReadMe button has a click handler');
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
		'data-readme-web-url': web,
		'data-readme-repo': 'example',
		'data-readme-app': 'app',
	}, true);
	assert.equal(result.calls.sidebarPrevented, true, 'the browser does not handle the click itself');
	assert.equal(result.calls.sidebarStopped, true, 'the click does not reach the rest of the sidebar');
	assert.equal(result.calls.loaded.length, 1, 'the README is loaded once');
	assert.equal(result.calls.loaded[0], result.popupOptions.items.src, 'the README is loaded into the open popup');
	assert.equal(result.calls.links.length, 1, 'the popup has one link');
	assert.equal(result.calls.links[0].attrs.href, web, 'the link goes to the GitHub page of the README');
	assert.match(result.calls.links[0].html, /target="_blank"/, 'the link opens in a new tab');
	assert.equal(result.sectionAttrs['data-readme-url'], 'https://raw.githubusercontent.com/example/app/main/README.md', 'the README is loaded from its raw address');
	result.calls.beforeClose();
	result.calls.afterClose();
	assert.equal(result.calls.credits, 0, 'closing the popup does not open the credits');
	assert.equal(result.calls.clickCleanup, true, 'closing the popup removes its click handler');
});

test('Info walkthrough loads the raw README but links to its GitHub page', () => {
	const { calls, sectionAttrs } = openReadme();
	assert.equal(calls.loaded.length, 1, 'the walkthrough is loaded once');
	assert.equal(sectionAttrs['data-readme-url'], 'https://raw.githubusercontent.com/unraid/community.applications/next/README.md', 'the walkthrough is loaded from its raw address');
	assert.equal(calls.links.length, 1, 'the walkthrough has one link');
	assert.equal(calls.links[0].attrs.href, 'https://github.com/unraid/community.applications/blob/next/README.md', 'the link goes to the GitHub page of the walkthrough');
	calls.beforeClose();
	assert.equal(calls.credits, 1, 'Info comes back as soon as the walkthrough starts to close');
	calls.afterClose();
	assert.equal(calls.credits, 1, 'Info is not opened again after the fade out');
});

test('README links bubble, outside presses close, and selection drags stay open', () => {
	const { calls, clickHandler, startHandler, popupOptions } = openReadme();
	const event = inside => ({
		target: { inside },
		stopImmediatePropagation() { calls.stopped = (calls.stopped || 0) + 1; },
		preventDefault() { calls.prevented = (calls.prevented || 0) + 1; },
	});
	assert.equal(popupOptions.closeOnBgClick, false, 'the popup does not close itself on a background click');
	clickHandler(event(true));
	assert.equal(calls.stopped || 0, 0, 'a click inside the README is passed on');
	assert.equal(calls.closed, 0, 'a click inside the README keeps the popup open');
	startHandler(event(true));
	clickHandler(event(false));
	assert.equal(calls.stopped, 1, 'a drag that ends outside is stopped');
	assert.equal(calls.prevented, 1, 'a drag that ends outside has no other effect');
	assert.equal(calls.closed, 0, 'a drag that ends outside keeps the popup open');
	startHandler(event(false));
	clickHandler(event(false));
	assert.equal(calls.closed, 1, 'a click that starts and ends outside closes the popup');
});
