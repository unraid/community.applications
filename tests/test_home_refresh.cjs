// Run with: node tests/test_home_refresh.cjs
const { assert } = require('./chatty.cjs');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const plugin = path.join(__dirname, '../source/community.applications/usr/local/emhttp/plugins/community.applications');
const helpers = fs.readFileSync(path.join(plugin, 'javascript/helpers.js'), 'utf8');
const page = fs.readFileSync(path.join(plugin, 'Apps.page'), 'utf8');

function extract(source, name) {
	const start = source.indexOf(`function ${name}(`);
	const end = source.indexOf('\n}\n', start);
	assert.ok(start >= 0 && end > start, `${name} is found in the source`);
	return source.slice(start, end + 3);
}
const refreshDisplay = extract(helpers, 'refreshDisplay');
const callbacks = ['postUninstallDocker', 'postUninstallPlugin', 'postLanguageRemove', 'pins'].map((name) => extract(page, name)).join('\n');

assert.match(fs.readFileSync(path.join(plugin, 'include/get_content_helpers.php'), 'utf8'), /<div class='ca_homeTemplates /, 'the server still marks the Home rows with ca_homeTemplates');

// selected: 'home', 'other', or null when a late menu refresh has cleared the selection.
function run(name, {selected, homeRows, currentpage = 1}) {
	const events = [];
	const wrap = (items) => ({
		length: items.length,
		hasClass: (name) => name === 'selectedMenu' && items.includes(selected),
		data: () => ({home: 'new', other: 'All'})[items[0]],
		each() {},
		not(selector) {
			assert.equal(selector, '.startupButton', 'only the Home item is left out');
			return wrap(items.filter((item) => item !== 'home'));
		},
		trigger() { items.forEach((item) => events.push(`click ${item}`)); },
	});
	const context = {
		data: {currentpage, maxPerPage: 12, selected: ''},
		$(selector) {
			if (selector === '.startupButton') return wrap(['home']);
			if (selector === '.selectedMenu') return wrap(selected ? [selected] : []);
			if (selector === '#templates_content .ca_homeTemplates') return wrap(homeRows ? ['row'] : []);
			return {...wrap([]), addClass() {}};
		},
		enableSearch() {}, myCloseAlert() {},
		setupActionCentre() { events.push('action centre'); },
		caRefreshInstalledMenuStates() { events.push('counts'); },
		appStore() { events.push('home'); },
		changeSortOrder() { events.push(name === 'pins' ? `list page ${context.data.currentpage}` : 'list'); },
		setPageOne() { context.data.currentpage = 1; },
		caLeaveDockerMode() {}, clearSearchBox() {}, clearCategory() {}, showSortIcons() {}, hideMultiInstall() {},
		post(options, callback) {
			if (options.action === 'pinnedApps') {
				context.data.currentpage = 2; // Infinite scroll can move the page while the request is open.
				callback({});
			}
			else events.push(`${options.action} ${options.maxPerPage}`);
		},
	};
	vm.runInNewContext(refreshDisplay + callbacks, context);
	context[name](name === 'pins' ? 'pinnedApps' : undefined);
	return events;
}

for (const [selected, state] of [['home', 'with Home selected'], [null, 'with no menu item selected']]) {
	const home = {selected, homeRows: true};
	assert.deepEqual(run('refreshDisplay', home), ['counts', 'home'], `a refresh on Home ${state} loads all of the Home rows again`);
	assert.deepEqual(run('refreshDisplay', {...home, currentpage: 3}), ['counts', 'home'], `a page number left from another list does not matter on Home ${state}`);
	for (const name of ['postUninstallPlugin', 'postLanguageRemove']) {
		assert.deepEqual(run(name, home), ['action centre', 'counts', 'home'], `${name} on Home ${state} updates the Action Centre and counts, and loads Home once`);
	}
	const docker = run('postUninstallDocker', home);
	assert.ok(docker.includes('counts'), `postUninstallDocker on Home ${state} updates the counts`);
	assert.deepEqual(docker.filter((event) => event !== 'counts'), ['action centre', 'home'], `postUninstallDocker on Home ${state} loads Home once`);
}
assert.deepEqual(run('refreshDisplay', {selected: 'other', homeRows: false}), ['counts', 'list'], 'a refresh in a category shows its list again');
assert.deepEqual(run('refreshDisplay', {selected: 'other', homeRows: false, currentpage: 3}), ['counts', 'display_content 36'], 'a refresh deep in a category loads every page up to that one');
assert.deepEqual(run('refreshDisplay', {selected: 'other', homeRows: true}), ['counts', 'list'], 'opening another list from Home shows that list');
for (const selected of ['home', null]) {
	assert.deepEqual(run('refreshDisplay', {selected, homeRows: false}), ['counts', 'list'], `restoring a list before the menu is ready does not go Home (selected: ${selected})`);
}
for (const selected of ['other', null]) {
	assert.deepEqual(run('pins', {selected, homeRows: true, currentpage: 3}), ['list page 1'], `opening Pinned Apps from Home shows the pinned list from page 1 (selected: ${selected})`);
}
assert.deepEqual(run('postUninstallPlugin', {selected: 'other', homeRows: false}), ['click other', 'action centre', 'counts', 'list'], 'removing a plugin in a category still clicks its menu item and shows the list again');
console.log('Home refresh tests passed');
