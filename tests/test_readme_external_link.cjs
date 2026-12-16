const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const { test } = require('node:test');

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
			assert.equal(event, 'click');
			assert.equal(selector, 'a,.ca_href,.dockerPopup');
			handler = callback;
		} };
		if (value === '#Link_Always_Allow') return { is() { return false; } };
		assert.equal(value, link);
		return {
			hasClass() { return false; },
			attr(name) { return link.attrs[name]; },
			closest(selector) { assert.equal(selector, '.caReadmeView'); return { length: insideReadme ? 1 : 0 }; },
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
	assert.equal(calls.prevented, true);
	assert.equal(calls.alerts.length, 1);
	assert.equal(calls.opens.length, 1);
	assert.equal(calls.opens[0][0], 'https://linuxserver.io/');
	assert.equal(calls.opens[0][1], '_blank');
	assert.equal(calls.opens[0][2], 'noopener,noreferrer');
	assert.equal(calls.banner, undefined);
});

test('other legacy links keep the existing open behavior', () => {
	const calls = clickReadmeLink(false);
	assert.equal(calls.opens.length, 1);
	assert.equal(calls.opens[0][2], undefined);
});
