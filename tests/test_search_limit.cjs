// Run with: node tests/test_search_limit.cjs
const { assert } = require('./chatty.cjs');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const plugin = path.join(__dirname, '../source/community.applications/usr/local/emhttp/plugins/community.applications');
const page = fs.readFileSync(path.join(plugin, 'Apps.page'), 'utf8').replace(/<\?[\s\S]*?\?>/g, '');
const clicks = fs.readFileSync(path.join(plugin, 'javascript/clickHandlers.js'), 'utf8');
const functions = ['doSidebarSearch', 'doSearch'].map(name => {
	const found = page.match(new RegExp(`^function ${name}\\([\\s\\S]*?^\\}`, 'm'));
	assert.ok(found, name + ' exists');
	return found[0];
}).join('\n');
const allResults = clicks.match(/"\.caShowAllResults", (function\(e\) \{[\s\S]*?^\t\})\);/m);
assert.ok(allResults, 'ALL RESULTS handler exists');

let box = '';
const posts = [];
const nothing = new Proxy(function() {}, { get: (_, key) => key === 'length' ? 0 : () => nothing });
const $ = selector => selector === '#searchBox' ? { val(value) { if (value === undefined) return box; box = value; return this; } } : nothing;
$.trim = value => String(value).trim();
const data = { searchEpoch: 0, searchLimitOverride: '', committedSearchFilter: '' };
const context = { data, $, swal: { close() {} }, dockerNotEnabled: false, stripTags: value => value, getMaxPerPage: () => 12 };
for (const name of ['closeSidebar', 'caLeaveDockerMode', 'hideMultiInstall', 'scrollToTop', 'caSyncHomeSearchSubtitle',
	'enableButtons', 'updateDisplay', 'caSyncSearchFilterCollapsed', 'caCloseSearchModal']) context[name] = () => {};
context.postNoSpin = (options, done) => {
	if (options.action === 'get_content') posts.push([options.filter, options.searchLimitOverride]);
	done(options.action === 'get_content' ? {} : []);
	return { fail() {} };
};
context.window = context;
vm.createContext(context);
vm.runInContext(functions + '\nvar showAllResults = ' + allResults[1], context);
const last = () => posts[posts.length - 1];

context.doSearch(false, 'Redis');
assert.deepEqual(last(), ['Redis', ''], 'a typed search follows the setting');
context.doSidebarSearch('Redis');
assert.deepEqual(last(), ['Redis', 'yes'], 'a link limits the search, even for the term already shown');
const count = posts.length;
context.doSearch(false, 'Redis');
assert.equal(posts.length, count, 'the same term does not search again');
assert.equal(data.searchLimitOverride, 'yes', 'and the results stay marked as limited');
context.showAllResults({ type: 'click', preventDefault() {} });
assert.deepEqual(last(), ['Redis', 'no'], 'ALL RESULTS widens the search');
context.doSearch(false, 'Plex');
assert.deepEqual(last(), ['Plex', ''], 'the next search follows the setting again');
context.doSidebarSearch('Redis');
data.committedSearchFilter = '';
context.doSearch(false, 'Redis');
assert.deepEqual(last(), ['Redis', ''], 'typing the term after leaving the search is not limited');

data.docker = 'searching docker';
context.caLeaveDockerMode = () => { data.docker = ''; };
context.dockerSearch = () => assert.fail('a link does not search Docker Hub');
context.doSidebarSearch('Plex');
assert.deepEqual(last(), ['Plex', 'yes'], 'a link leaves Docker Hub mode');

// The count line offers ALL RESULTS only for a search that is limited.
const countLine = page.match(/^function caUpdateDisplayCount\([\s\S]*?^\}/m);
assert.ok(countLine, 'caUpdateDisplayCount exists');
function shown(state, total, settingOn = false) {
	let output = '';
	const line = { length: 1, empty() { output = ''; return this; }, hide() { return this; }, show() { return this; },
		html(value) { output = value; return this; }, text(value) { output = value; return this; } };
	const span = () => ({ text(value) { this.value = value; return this; }, prop() { return this.value; }, html() { return this.value; } });
	const query = selector => selector === '.ca_displayCount' ? line : selector === '<span></span>' ? span()
		: selector === '#caSettingsFlags' ? { hasClass: () => settingOn } : nothing;
	Object.assign(query, { trim: $.trim, isArray: Array.isArray });
	const scope = { $: query, tr: value => value, stripTags: value => value, caCardCache: { cache: Array(total), offset: 0 },
		data: { totalApps: total, searchActive: true, searchFlag: false, committedSearchFilter: 'Redis', ...state } };
	vm.runInNewContext(countLine[0] + '\ncaUpdateDisplayCount();', scope);
	return output;
}
assert.match(shown({ searchLimitOverride: 'yes' }, 3), /ALL RESULTS/, 'a search from a link offers ALL RESULTS');
assert.match(shown({ searchLimitOverride: 'yes' }, 1), /ALL RESULTS/, 'also for a single match');
assert.match(shown({ searchLimitOverride: '' }, 3, true), /ALL RESULTS/, 'also when the setting limits');
assert.doesNotMatch(shown({ searchLimitOverride: '' }, 3), /ALL RESULTS/, 'a search that is not limited does not offer ALL RESULTS');
assert.doesNotMatch(shown({ searchLimitOverride: 'no' }, 3, true), /ALL RESULTS/, 'a search that was widened does not offer ALL RESULTS');
assert.doesNotMatch(shown({ searchLimitOverride: 'yes', committedSearchFilter: '' }, 3), /ALL RESULTS/, 'not on a category page');

const body = name => page.match(new RegExp(`^function ${name}\\([\\s\\S]*?^\\}`, 'm'))[0];
assert.match(body('getContent'), /searchLimitOverride:data\.searchLimitOverride\}/, 'a category inside the search keeps the limit');
assert.match(body('caShowInApps'), /data\.searchLimitOverride = "";/, 'one app shown by address is not a limited search');
assert.match(body('saveState'), /state\.searchLimit\s*=\s*data\.searchLimitOverride;/, 'the limit is saved with the page');
assert.match(body('restoreState'), /data\.searchLimitOverride = s\.searchLimit \|\| "";/, 'the limit is restored with the page');

console.log('PASS: Search links limit only their own search');
