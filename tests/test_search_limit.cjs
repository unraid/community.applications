// Run with: node tests/test_search_limit.cjs
const { assert } = require('./chatty.cjs');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const plugin = path.join(__dirname, '../source/community.applications/usr/local/emhttp/plugins/community.applications');
const page = fs.readFileSync(path.join(plugin, 'Apps.page'), 'utf8').replace(/<\?[\s\S]*?\?>/g, '');
const clicks = fs.readFileSync(path.join(plugin, 'javascript/clickHandlers.js'), 'utf8');
const functions = ['doSidebarSearch', 'doSearch', 'caSearchAgain', 'caSetAllResults'].map(name => {
	const found = page.match(new RegExp(`^function ${name}\\([\\s\\S]*?^\\}`, 'm'));
	assert.ok(found, name + ' exists');
	return found[0];
}).join('\n');
const handlers = {
	caShowAllResults: clicks.match(/"click", "\.caShowAllResults", (function\(\) \{.*\})\);/),
	caLimitResults: clicks.match(/"click", "\.caLimitResults", (function\(\) \{.*\})\);/),
};
for (const name in handlers) assert.ok(handlers[name], name + ' has a handler');

let box = '';
const posts = [];
const nothing = new Proxy(function() {}, { get: (_, key) => key === 'length' ? 0 : () => nothing });
const $ = selector => selector === '#searchBox' ? { val(value) { if (value === undefined) return box; box = value; return this; } } : nothing;
$.trim = value => String(value).trim();
const data = { searchEpoch: 0, searchAllResults: false, committedSearchFilter: '' };
let more = true; // All Results has more
let silent = false; // the server does not answer
let fallback = false; // the server found nothing by name
const context = { data, $, swal: { close() {} }, dockerNotEnabled: false, stripTags: value => value, getMaxPerPage: () => 12 };
for (const name of ['closeSidebar', 'caLeaveDockerMode', 'hideMultiInstall', 'scrollToTop', 'caSyncHomeSearchSubtitle',
	'enableButtons', 'updateDisplay', 'caSyncSearchFilterCollapsed', 'caCloseSearchModal']) context[name] = () => {};
context.postNoSpin = (options, done) => {
	if (options.action === 'get_content') posts.push([options.filter, options.searchAllResults]);
	if (!silent) done(options.action === 'get_content' ? { allResults: fallback || options.searchAllResults === 'yes', moreResults: more && options.searchAllResults !== 'yes' } : []);
	return { fail() {} };
};
context.window = context;
vm.createContext(context);
vm.runInContext(functions + '\nvar buttons = { caShowAllResults: ' + handlers.caShowAllResults[1] + ', caLimitResults: ' + handlers.caLimitResults[1] + ' };', context);
const last = () => posts[posts.length - 1];
const click = name => { context.buttons[name]({ type: 'click', preventDefault() {} }); };

context.doSearch(false, 'Redis');
assert.deepEqual(last(), ['Redis', ''], 'a search only looks at names');
click('caShowAllResults');
assert.deepEqual(last(), ['Redis', 'yes'], 'More Results looks at everything');
const count = posts.length;
context.doSearch(false, 'Redis');
assert.equal(posts.length, count, 'the same term does not search again');
assert.equal(data.searchAllResults, true, 'and still shows all results');
click('caLimitResults');
assert.deepEqual(last(), ['Redis', ''], 'Limit Results only looks at names again');
assert.equal(data.searchAllResults, false, 'and the page knows');
click('caShowAllResults');
assert.equal(data.searchNoNames, false, 'all results that were asked for can be limited again');
context.doSidebarSearch('Redis');
assert.deepEqual(last(), ['Redis', ''], 'a link only looks at names, even for the term already shown');
click('caShowAllResults');
context.doSearch(false, 'Plex');
assert.deepEqual(last(), ['Plex', ''], 'the next search only looks at names again');
fallback = true;
context.doSearch(false, 'Movies');
assert.deepEqual(last(), ['Movies', ''], 'the page does not ask for all results itself');
assert.equal(data.searchAllResults, true, 'but knows that the server showed them');
assert.equal(data.searchNoNames, true, 'because no name matched');
fallback = false;
context.doSearch(false, 'Redis');
assert.equal(data.searchAllResults, false, 'the next search starts over');
assert.equal(data.searchNoNames, false, 'completely');

more = false;
context.doSearch(false, 'Tautulli');
assert.equal(data.searchNoMore, true, 'the page knows that All Results has nothing more');
more = true;
context.doSearch(false, 'Redis');
assert.equal(data.searchNoMore, false, 'the next search can have more');
click('caShowAllResults');
assert.equal(data.searchNoMore, false, 'all results can always be limited');

more = false;
context.doSearch(false, 'Tautulli');
context.caSetAllResults({});
assert.equal(data.searchNoMore, true, 'a category or the repositories of the same search do not change that');
silent = true;
context.doSearch(false, 'Sonarr');
context.caSetAllResults({});
assert.equal(data.searchNoMore, false, 'a search without an answer does not keep it from the search before');
silent = false;
data.searchInProgress = false;
more = true;
context.doSearch(false, 'Redis');

data.docker = 'searching docker';
context.caLeaveDockerMode = () => { data.docker = ''; };
context.dockerSearch = () => assert.fail('a link does not search Docker Hub');
context.doSidebarSearch('Plex');
assert.deepEqual(last(), ['Plex', ''], 'a link leaves Docker Hub mode');

// The button at the bottom of the screen.
/* A category that is opened during a search */
function openedDuringSearch(meanwhile) {
	const sent = [];
	const source = ['getContent', 'caSetAllResults'].map(name => page.match(new RegExp(`^function ${name}\\([\\s\\S]*?^\\}`, 'm'))[0]).join('\n');
	const find = selector => selector === '#searchBox' ? { val: () => 'movies' } : nothing;
	Object.assign(find, { trim: $.trim, find: () => null });
	let finished;
	const running = { readyState: 1, always(callback) { finished = callback; } };
	const state = { listRequest: 1, searchEpoch: 1, searchSent: 1, searchInProgress: true, searchAllResults: false, listPost: running };
	const context = { data: state, $: find, inlineSearchAwesomplete: null, cssVar: () => '', getMaxPerPage: () => 12,
		post(options) { sent.push(options); return { fail() {} }; } };
	for (const name of ['caLeaveDockerMode', 'enableSearch', 'caRefreshSortMenu', 'updateDisplay']) context[name] = () => {};
	context.window = context;
	vm.runInNewContext(source + '\ngetContent(false, "Media:", "", false);', context);
	assert.equal(sent.length, 0, 'a category waits for the running search');
	if (meanwhile) meanwhile(state);
	running.readyState = 4;
	context.caSetAllResults({ allResults: true, moreResults: false });
	finished();
	return sent.map(options => [options.category, options.filter, options.searchAllResults]);
}
assert.deepEqual(openedDuringSearch(), [['Media:', 'movies', 'yes']], 'then it looks at all results, the same as the search');
assert.deepEqual(openedDuringSearch(state => { state.listRequest++; }), [], 'it is not sent when another list was opened meanwhile');
assert.deepEqual(openedDuringSearch(state => { state.searchEpoch++; }), [], 'or when the search was left');

const update = page.match(/^function caUpdateAllResults\([\s\S]*?^\}/m);
assert.ok(update, 'caUpdateAllResults exists');
function shown(state) {
	const hidden = {};
	const query = selector => ({ html() { return this; }, toggleClass(name, on) { assert.equal(name, 'ca_hide'); assert.equal(typeof on, 'boolean'); hidden[selector] = on; } });
	query.trim = $.trim;
	vm.runInNewContext(update[0] + '\ncaUpdateAllResults();', { $: query, caFavouriteChanges: () => ({ add: [], remove: [] }),
		data: { searchActive: true, searchFlag: false, searchAllResults: false, searchNoNames: false, searchNoMore: false, committedSearchFilter: 'Redis', docker: '', ...state } });
	if (hidden['.caAllResultsBar']) return '';
	return ['.caShowAllResults', '.caLimitResults'].filter(name => !hidden[name]).join();
}
assert.equal(shown({}), '.caShowAllResults', 'a search offers More Results');
assert.equal(shown({ searchAllResults: true }), '.caLimitResults', 'and Limit Results when it shows them');
assert.equal(shown({ searchAllResults: true, searchNoNames: true }), '', 'nothing when no name matches');
assert.equal(shown({ searchNoMore: true }), '', 'nothing when All Results has nothing more');
assert.equal(shown({ docker: 'searching docker' }), '', 'nothing on Docker Hub');
assert.equal(shown({ committedSearchFilter: '', searchActive: false }), '', 'nothing without a search');
assert.equal(shown({ committedSearchFilter: '', committedSearchSubtitleFor: '' }), '', 'nothing on a category page');
assert.equal(shown({ searchActive: false, committedSearchSubtitleFor: 'Redis' }), '.caShowAllResults', 'one app shown by address offers it');
assert.match(page, /caUpdateDisplayCount\(\);\n\tcaUpdateAllResults\(\);/, 'it follows every new list');

const body = name => page.match(new RegExp(`^function ${name}\\([\\s\\S]*?^\\}`, 'm'))[0];
assert.match(body('getContent'), /searchAllResults:data\.searchAllResults \? "yes" : ""\}/, 'a category inside the search keeps all results');
assert.match(body('caShowInApps'), /data\.searchAllResults = false;/, 'one app shown by address is not all results');
assert.match(body('saveState'), /state\.searchAllResults = data\.searchAllResults;/, 'it is saved with the page');
assert.match(body('restoreState'), /data\.searchAllResults = s\.searchAllResults === true;/, 'and restored with the page');

console.log('PASS: Searches look at names until All Results is used');
