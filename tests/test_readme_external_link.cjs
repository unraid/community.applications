const { assert } = require('./chatty.cjs');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const { test } = require('./chatty.cjs');

const source = fs.readFileSync(path.join(__dirname,
	'../source/community.applications/usr/local/emhttp/plugins/community.applications/javascript/clickHandlers.js'), 'utf8');
const match = source.match(/\$\("body"\)\.on\("click", "a,\.ca_href,\.dockerPopup", function\(e\) \{[\s\S]*?\n\t\t\}\);/);
assert.ok(match, 'legacy external-link click handler exists');

function clickReadmeLink(insideReadme) {
	const calls = { opens: [], alerts: [], prevented: false };
	const link = {
		attrs: { href: 'https://linuxserver.io/', target: '_blank', rel: 'noopener noreferrer' },
		insideReadme,
	};
	let handler;
	function $(value) {
		if (value === 'body') return { on(event, selector, callback) {
			assert.equal(event, 'click', 'the page listens for clicks');
			assert.equal(selector, 'a,.ca_href,.dockerPopup', 'the listener covers links and Docker popups');
			handler = callback;
		} };
		if (value === '#Link_Always_Allow') return { is() { return false; } };
		assert.equal(value, link, 'only the clicked link is read');
		return {
			hasClass() { return false; },
			attr(name) { return link.attrs[name]; },
			closest(selector) { assert.equal(selector, '.caReadmeView', 'the handler looks whether the link is inside a README'); return { length: insideReadme ? 1 : 0 }; },
		};
	}
	$.cookie = () => '{}';
	const context = {
		$,
		URL,
		window: {
			location: { origin: 'https://unraid.local' },
			open(...args) { calls.opens.push(args); return null; },
		},
		isValidURL(url) { return new URL(url); },
		tr: value => value,
		swal(options, callback) { calls.alerts.push(options); callback(true); },
		addBannerWarning() { calls.banner = true; },
		removeBannerWarning() {},
		setTimeout() {},
	};
	vm.runInNewContext(match[0], context);
	handler.call(link, { preventDefault() { calls.prevented = true; } });
	return calls;
}

test('confirmed README link keeps opener and referrer isolation', () => {
	const calls = clickReadmeLink(true);
	assert.equal(calls.prevented, true, 'the browser does not follow the link itself');
	assert.equal(calls.alerts.length, 1, 'the user is asked once');
	assert.equal(calls.opens.length, 1, 'one window is opened');
	assert.equal(calls.opens[0][0], 'https://linuxserver.io/', 'the window shows the address of the link');
	assert.equal(calls.opens[0][1], '_blank', 'the window is a new tab');
	assert.equal(calls.opens[0][2], 'noopener,noreferrer', 'the new tab gets neither the opener nor the referrer');
	assert.equal(calls.banner, undefined, 'no warning about a blocked popup is shown');
});

test('other legacy links keep the existing open behavior', () => {
	const calls = clickReadmeLink(false);
	assert.equal(calls.opens.length, 1, 'a link outside a README opens one window');
	assert.equal(calls.opens[0][2], undefined, 'a link outside a README opens as it did before');
});

test('quotes in a link are encoded for later click handlers', () => {
	const capture = source.match(/document\.addEventListener\("click", function\(e\) \{\n\t\t\$\(e\.target\)\.closest\("a,[\s\S]*?\n\t\}, true\);/);
	assert.ok(capture, 'capture-phase encoder exists');
	const click = attrs => {
		const link = { attr(name, value) { if (value === undefined) return attrs[name]; attrs[name] = value; return link; } };
		vm.runInNewContext(capture[0], {
			document: { addEventListener(event, handler, useCapture) { assert.equal(useCapture, true, 'the encoder runs before the other click handlers'); handler({ target: 'x' }); } },
			$: value => value === 'x' ? { closest: () => ({ each(fn) { fn.call('link'); } }) } : link,
		});
		return attrs;
	};
	assert.deepEqual(click({ href: "https://example.com/'a'b" }), { href: 'https://example.com/%27a%27b' }, 'quotes in a link are encoded');
	assert.deepEqual(click({ 'data-href': "https://example.com/it's" }), { 'data-href': 'https://example.com/it%27s' }, 'a quote in a data link is encoded');
	assert.deepEqual(click({ href: "javascript:show('x')" }), { href: "javascript:show('x')" }, 'a script link is left alone');
});
