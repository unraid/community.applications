// Run with: node tests/test_plugin_changelog_version.cjs
// The sidebar shows the version that came with the change log of a plugin.
const { assert } = require('./chatty.cjs');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const plugin = path.join(__dirname, '../source/community.applications/usr/local/emhttp/plugins/community.applications');
const page = fs.readFileSync(path.join(plugin, 'Apps.page'), 'utf8');
const skin = fs.readFileSync(path.join(plugin, 'skins/Narrow/skin.php'), 'utf8');
const source = page.match(/^function caLoadSidebarTemplateChanges\([^]*?^}/m)[0];

function versionAfter(result, stillOpen = true) {
	let shown = 'feed';
	const attrs = {'data-changes-id': 'c', 'data-changes-url': 'https://example.com/a.plg'};
	const section = {length: 1, data() {}, attr: name => attrs[name]};
	const chain = new Proxy(function() {}, {get: (t, key) => key === 'length' ? 0 : () => chain, apply: () => chain});
	const $ = selector => {
		if (selector === '#sidenavContent .ca_template_changes[data-changes-url]') return {length: 1, each(fn) { fn.call(section); }};
		if (selector === section) return section;
		if (selector === '#sidenavContent #c') return stillOpen ? section : {length: 0};
		if (selector === '#sidenavContent .caPluginVersion') return {text(value) { shown = value; }};
		return chain;
	};
	$.post = () => ({done(fn) { fn(result); return {fail() {}}; }});
	vm.runInNewContext(source + '\ncaLoadSidebarTemplateChanges();', {
		$, execURL: '', data: {}, Promise: function(run) { run(() => {}, () => {}); return {then: () => ({catch() {}})}; },
		caIsPublicHttpUrlJs: () => true, tr: text => text,
	});
	return shown;
}
assert.equal(versionAfter({ok: true, content: 'x', version: '23'}), '23');
assert.equal(versionAfter({ok: true, content: 'x', version: ''}), 'feed', 'A file without a version leaves that of the feed');
assert.equal(versionAfter({ok: true, content: 'x'}), 'feed', 'Containers have no version');
assert.equal(versionAfter({ok: false}), 'feed', 'A failed download leaves the version of the feed');
assert.equal(versionAfter({ok: true, content: 'x', version: '23'}, false), 'feed', 'Another app was opened in the meantime');
for (const row of ['Upgrade Version', 'Current Version']) {
	assert.match(skin, new RegExp(`tr\\("${row}"\\)\\."</td><td class='popupTableRight caPluginVersion'>`));
}
assert.doesNotMatch(skin, /tr\("Installed Version"\)[^\n]*caPluginVersion/);
console.log('PASS: version of a plugin follows its change log');
