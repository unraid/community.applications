// Run with: node tests/test_search_limit.cjs
const assert = require('node:assert/strict');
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
};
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

// changeMax() saves every setting, so the override must not be set before it.
const exec = fs.readFileSync(path.join(plugin, 'include/exec.php'), 'utf8');
const content = exec.slice(exec.indexOf('\nfunction get_content()'), exec.indexOf('\nfunction force_update_skip()'));
assert.ok(content.lastIndexOf('changeMax(') > 0);
assert.ok(content.indexOf("['searchLimitToName'] =") > content.lastIndexOf('changeMax('), 'the override is never saved as the setting');

console.log('PASS: Search links limit only their own search');
