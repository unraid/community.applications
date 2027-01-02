// Run with: node tests/test_search_left_early.cjs
// A search that was left or that failed must not block the next one.
const { assert } = require('./chatty.cjs');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const plugin = path.join(__dirname, '../source/community.applications/usr/local/emhttp/plugins/community.applications');
const page = fs.readFileSync(path.join(plugin, 'Apps.page'), 'utf8').replace(/<\?[^]*?\?>/g, '');
const helpers = fs.readFileSync(path.join(plugin, 'javascript/helpers.js'), 'utf8');
const clicks = fs.readFileSync(path.join(plugin, 'javascript/clickHandlers.js'), 'utf8');
function read(source, name) {
	const found = source.match(new RegExp(`^function ${name}\\([^]*?^\\}`, 'm'));
	assert.ok(found, `${name} exists`);
	return found[0];
}
const inline = clicks.match(/^\t\(function\(\) \{\n\t\tvar lastCommitted = "";[^]*?^\t\}\)\(\);/m);
assert.ok(inline, 'the search box handler exists');

const ignore = helpers.match(/"\.ca_fatalIgnoreBtn"\)\.off\("click\.caFatal"\)\.on\("click\.caFatal", (function\(\) \{[^]*?\n\t\t\t\}|\w+)\);/);
assert.ok(ignore, 'the Ignore button handler exists');

/* The real search functions and the real search box handler. Requests wait until they are answered or fail. */
function openPage() {
	const boxes = {}, handlers = {}, running = [], searches = [], drawn = [], terms = [];
	let typed, menu, most = 0, home = 0;
	const element = selector => {
		const el = new Proxy({}, { get: (_, key) => {
			if (key === 'length') return selector === '.sortIcons' ? 1 : 0;
			if (key === 'val') return value => { if (value === undefined) return boxes[selector] || ''; boxes[selector] = value; return el; };
			if (key === 'on') return (event, target, callback) => { handlers[`${event} ${target}`] = callback; return el; };
			if (key === 'each') return callback => { callback.call(selector); return el; };
			if (key === 'hasClass') return name => name === 'enabledIcon' && !context.unsorted;
			if (key === 'is') return () => false;
			if (key === 'attr') return () => selector;
			if (key === 'addClass') return name => { if (selector === '.categoryMenu') menu = name; return el; };
			if (key === 'text') return () => '';
			return () => el;
		} });
		return el;
	};
	const $ = target => element(target);
	$.find = () => [];
	$.trim = value => String(value).trim();
	function post(options, callback) {
		const failed = [], always = [];
		const request = { readyState: 1, options, fail(callback) { failed.push(callback); return request; }, always(callback) { always.push(callback); return request; },
			end(works) { running.splice(running.indexOf(request), 1); request.readyState = works ? 4 : 0; if (works) callback(options.action === 'getCategoriesPresent' ? [] : { display: [options.filter, options.category].filter(Boolean).join(' in ') }); else failed.forEach(callback => callback()); always.forEach(callback => callback()); } };
		running.push(request);
		if (options.action === 'get_content') searches.push(options.filter);
		most = Math.max(most, running.filter(request => request.options.action === 'get_content').length);
		return request;
	}
	const context = { $, data: { searchEpoch: 0, searchInProgress: false, committedSearchFilter: '' }, dockerNotEnabled: false, searchBoxAwesomplete: null, inlineSearchAwesomplete: null, post, postNoSpin: post,
		stripTags: value => value, getMaxPerPage: () => 12, setInterval() {}, clearTimeout() { typed = null; }, setTimeout(callback) { typed = callback; },
		updateDisplay(cards) { drawn.push(cards); terms.push(context.data.committedSearchFilter); }, caLeaveDockerMode() { context.data.docker = ''; }, appStore() { home++; }, cssVar: () => '' };
	context.window = context;
	const source = ['doSearch', 'clearSearchBox', 'caShowInApps', 'dockerSearch', 'getContent', 'changeCategory'].map(name => read(page, name)).join('\n') + '\n' + ['caDismissFatalReloadBanner', 'caNextListRequest', 'hideMultiInstall', 'caSearchWithSortOrder'].map(name => read(helpers, name)).join('\n') + '\n' + inline[0] + `\nvar clickIgnore = ${ignore[1]};`;
	for (const name of source.match(/\b(?:ca[A-Z]\w*|hide\w+|show\w+|scrollToTop|enable\w+|clearMultiInstall|populateAutoComplete|downloadStatistics|initializeAppStore|appStore|updateContent)\b/g))
		if (!(name in context) && !source.includes(`function ${name}(`) && !source.includes(`window.${name} =`)) context[name] = () => {};
	vm.createContext(context);
	vm.runInContext(source, context);
	const find = action => { const request = running.find(request => request.options.action === action); assert.ok(request, `${action} is running`); return request; };
	return { context, searches, drawn, terms, running, most: () => most, home: () => home, menu: () => menu,
		answer(action = running[0].options.action) { find(action).end(true); },
		fail(action = running[0].options.action) { find(action).end(false); },
		finish() { while (running.length) running[0].end(true); },
		type(text) { boxes['#caInlineSearchBox'] = text; handlers['input #caInlineSearchBox'].call('#caInlineSearchBox'); const run = typed; typed = null; run(); } };
}

const ways = {
	'another view is opened': opened => opened.context.clearSearchBox(),
	'one app is shown from its link': opened => opened.context.caShowInApps('https://example.com/app.xml', 'App'),
	'the search fails': opened => { opened.fail(); opened.context.clickIgnore(); },
};
const starts = { 'typing in the box': (opened, term) => opened.type(term), 'starting it directly': (opened, term) => opened.context.doSearch(false, term) };
for (const [way, leave] of Object.entries(ways)) {
	for (const answered of [0, 1]) {
		for (const [start, search] of Object.entries(starts)) {
			for (const next of way === 'the search fails' && answered ? ['plex'] : ['plex', 'sonarr']) {
				const opened = openPage();
				search(opened, 'sonarr');
				if (answered) opened.answer();
				leave(opened);
				const before = opened.drawn.length;
				search(opened, next);
				opened.finish();
				const when = `when ${way} ${answered ? 'while the menu is updated' : 'before its answer'}`;
				assert.deepEqual([opened.searches.join(), opened.drawn[opened.drawn.length - 1]], ['sonarr,' + next, next], `${start} finds ${next === 'sonarr' ? 'the same term again' : 'another term'} ${when}`);
				assert.deepEqual([opened.most(), opened.context.data.searchInProgress], [1, false], `only one search runs on the server ${when}`);
				assert.ok(!opened.drawn.slice(before).some(cards => cards === 'sonarr' && next !== 'sonarr'), `the late answer is not shown ${when}`);
			}
		}
	}
}

/* Neither answer of the search that was left ends the new one. */
for (const answered of [0, 1]) {
	const opened = openPage();
	opened.type('sonarr');
	if (answered) opened.answer();
	opened.context.clearSearchBox();
	opened.type('plex');
	opened.answer(answered ? 'getCategoriesPresent' : 'get_content');
	assert.equal(opened.context.data.searchInProgress, true, `late answer ${answered + 1} of the first search does not end the second one`);
	opened.type('radarr');
	assert.deepEqual(opened.searches, ['sonarr', 'plex'], 'a term typed during the second search waits');
	opened.finish();
	assert.deepEqual([opened.searches.join(), opened.drawn[opened.drawn.length - 1]], ['sonarr,plex,radarr', 'radarr'], 'and is searched when the second search is done');
}
/* The same for a search that was left and then fails. */
for (const answered of [0, 1]) {
	const opened = openPage();
	opened.type('sonarr');
	if (answered) opened.answer();
	opened.context.clearSearchBox();
	opened.type('plex');
	opened.fail(answered ? 'getCategoriesPresent' : 'get_content');
	assert.deepEqual([opened.context.data.searchInProgress, opened.context.data.committedSearchFilter], [true, 'plex'], `failed request ${answered + 1} of the first search does not end the second one`);
}
/* A search that waits for a request is not sent once it was left as well. */
{
	const opened = openPage();
	opened.type('sonarr');
	opened.context.clearSearchBox();
	opened.type('plex');
	opened.context.clearSearchBox();
	opened.finish();
	assert.deepEqual([opened.searches, opened.drawn], [['sonarr'], []], 'a waiting search that was left is not sent');
}
/* A term typed during any search is searched when that one ends. */
for (const [start, search] of Object.entries(starts)) {
	const opened = openPage();
	search(opened, 'sonarr');
	opened.type('plex');
	assert.deepEqual(opened.searches, ['sonarr'], `after ${start}, a term typed during the search waits`);
	opened.finish();
	assert.deepEqual(opened.searches, ['sonarr', 'plex'], `after ${start}, that term is searched next`);
}
/* Ignore searches for the waiting term, but only when no search is running. */
{
	const opened = openPage();
	opened.type('sonarr');
	opened.type('plex');
	opened.context.clickIgnore();
	assert.deepEqual([opened.searches.length, opened.context.data.searchInProgress], [1, true], 'Ignore for another request does not end a running search');
	opened.fail();
	opened.context.caDismissFatalReloadBanner();
	assert.equal(opened.searches.length, 1, 'closing the message without Ignore, before a reload, starts no search');
	opened.context.clickIgnore();
	assert.deepEqual(opened.searches, ['sonarr', 'plex'], 'Ignore searches for the term typed during the failed search');
}
/* A Docker Hub search that was left or that failed. */
for (const [way, leave] of [['left for a category', opened => { opened.context.caLeaveDockerMode(); opened.answer('search_dockerhub'); }], ['failed', opened => { opened.fail('search_dockerhub'); opened.context.clickIgnore(); }]]) {
	const opened = openPage();
	opened.context.data.docker = 'searching docker';
	opened.type('nginx');
	leave(opened);
	opened.context.data.docker = '';
	opened.type('plex');
	assert.deepEqual(opened.searches, ['plex'], `typing searches again after a Docker Hub search was ${way}`);
}
/* A category opened while a search waits asks for the term itself, and stays on screen. */
{
	const opened = openPage();
	opened.type('sonarr');
	opened.context.clearSearchBox();
	opened.type('plex');
	opened.context.changeCategory('MediaApp');
	opened.type('radarr');
	opened.answer();
	assert.deepEqual(opened.drawn, [], 'the search that was left is not shown');
	opened.answer();
	opened.finish();
	assert.deepEqual([opened.searches.join(), opened.context.data.searchInProgress], ['sonarr,plex,radarr', false], 'only the category asks for the term, and a term typed later is searched');
}
{
	const opened = openPage();
	opened.type('sonarr');
	opened.context.clearSearchBox();
	opened.type('plex');
	opened.context.changeCategory('MediaApp');
	opened.context.$('.categoryMenu').addClass('caMenuDisabled');
	opened.finish();
	assert.equal(opened.menu(), 'caMenuEnabled', 'every category can be opened again, whatever the search before left');
	assert.deepEqual([opened.drawn, opened.context.data.searchInProgress], [['plex in MediaApp'], false], 'a category opened while a search waits stays on screen');
}
/* The same when the search was already sent: its answer does not replace the category. */
{
	const opened = openPage();
	opened.type('plex');
	opened.context.changeCategory('MediaApp');
	opened.finish();
	assert.deepEqual([opened.drawn, opened.context.data.searchInProgress], [['plex in MediaApp'], false], 'a category opened during a search stays on screen');
	assert.equal(opened.most(), 1, 'and waits for that search, so the server stores the list of the category last');
}
/* When that category fails, the term can be searched again. A failed category that was left changes nothing. */
{
	const opened = openPage();
	opened.type('sonarr');
	opened.context.clearSearchBox();
	opened.type('plex');
	opened.context.changeCategory('MediaApp');
	opened.answer();
	opened.fail();
	opened.context.clickIgnore();
	opened.type('plex');
	opened.finish();
	assert.deepEqual(opened.drawn, ['plex'], 'the same term is searched again after the category failed');
	opened.context.changeCategory('MediaApp');
	opened.type('radarr');
	opened.fail();
	assert.equal(opened.context.data.committedSearchFilter, 'radarr', 'a failed category that was left does not touch the newer search');
}
/* The next category that works shows the results of the term, so the term counts as searched again. */
{
	const opened = openPage();
	opened.type('plex');
	opened.finish();
	opened.context.changeCategory('MediaApp');
	opened.fail();
	opened.context.clickIgnore();
	opened.context.changeCategory('Backup');
	opened.finish();
	assert.deepEqual([opened.drawn, opened.terms], [['plex', 'plex in Backup'], ['plex', 'plex']], 'the results of the next category belong to the term again');
}
/* The box does not wait for a search that was not started, because its term is already shown or nothing is left of it. */
for (const [name, start] of Object.entries({
	'the search failed and a category showed the term': opened => { opened.type('sonarr'); opened.fail(); opened.context.clickIgnore(); opened.context.changeCategory('MediaApp'); opened.finish(); },
	'a category failed and the next one showed the term': opened => { opened.type('sonarr'); opened.finish(); opened.context.changeCategory('MediaApp'); opened.fail(); opened.context.clickIgnore(); opened.context.changeCategory('Backup'); opened.finish(); },
	'only a tag was typed': opened => { opened.context.stripTags = value => value === 'sonarr' ? '' : value; },
})) {
	const opened = openPage();
	start(opened);
	opened.type('sonarr');
	opened.type('plex');
	opened.finish();
	assert.equal(opened.drawn[opened.drawn.length - 1], 'plex', `the next term is searched after ${name}`);
}
/* Without a sort order the search first asks for one. It is given up when it is left before that answer. */
for (const left of [false, true]) {
	const opened = openPage();
	opened.context.unsorted = true;
	opened.type('sonarr');
	assert.deepEqual(opened.searches, [], 'the search waits for the sort order');
	opened.context.unsorted = false;
	if (left) {
		opened.context.clearSearchBox();
		opened.answer('defaultSortOrder');
		opened.type('plex');
	}
	opened.finish();
	assert.deepEqual([opened.searches, opened.drawn], left ? [['plex'], ['plex']] : [['sonarr'], ['sonarr']], left ? 'a search left before the sort order arrived is not sent' : 'the search is sent after the sort order arrived');
}
/* Ignore for another request while the sort order is asked for: that search goes on, and the waiting term comes after it. */
for (const waiting of [false, true]) {
	const opened = openPage();
	opened.context.unsorted = true;
	opened.type('sonarr');
	if (waiting) opened.type('plex');
	opened.context.clickIgnore();
	opened.answer('defaultSortOrder');
	opened.context.unsorted = false;
	opened.finish();
	assert.deepEqual(opened.searches, waiting ? ['sonarr', 'plex'] : ['sonarr'], `no term is lost after Ignore during the sort order request${waiting ? ', with a term waiting' : ''}`);
}
/* When the sort order request itself failed, Ignore frees the box. */
{
	const opened = openPage();
	opened.context.unsorted = true;
	opened.type('sonarr');
	opened.type('plex');
	opened.fail('defaultSortOrder');
	opened.context.unsorted = false;
	opened.context.clickIgnore();
	opened.finish();
	assert.deepEqual(opened.searches, ['plex'], 'the waiting term is searched after the sort order request failed');
}
/* A sort order request of a search that was left does not hold back a waiting term. */
{
	const opened = openPage();
	opened.context.unsorted = true;
	opened.type('sonarr');
	opened.context.clearSearchBox();
	opened.context.unsorted = false;
	opened.context.doSearch(false, 'radarr');
	opened.type('plex');
	opened.fail('get_content');
	opened.context.clickIgnore();
	opened.finish();
	assert.deepEqual(opened.searches, ['radarr', 'plex'], 'the waiting term is searched although an older sort order request still runs');
}
/* The same when that older search still had the box, or gave it to a newer typed one. */
for (const [name, start] of Object.entries({
	'another search was started directly': opened => opened.context.doSearch(false, 'plex'),
	'it was left and another term was typed': opened => { opened.context.clearSearchBox(); opened.type('plex'); },
})) {
	const opened = openPage();
	opened.context.unsorted = true;
	opened.type('sonarr');
	opened.context.unsorted = false;
	start(opened);
	opened.fail('get_content');
	opened.context.clickIgnore();
	opened.answer('defaultSortOrder');
	opened.type('radarr');
	opened.finish();
	assert.deepEqual(opened.searches, ['plex', 'radarr'], `the box is free after a failed search when a search waited for the sort order and ${name}`);
}
/* Emptying the box after a failed search leaves the search. */
for (const during of [false, true]) {
	const opened = openPage();
	opened.type('sonarr');
	if (during) opened.type('');
	opened.fail();
	opened.context.clickIgnore();
	if (!during) opened.type('');
	assert.equal(opened.home(), 1, `emptying the box ${during ? 'during' : 'after'} a failed search goes home`);
}
/* Nothing is sent while the page is about to reload. */
{
	const opened = openPage();
	opened.type('sonarr');
	opened.context.clearSearchBox();
	opened.type('plex');
	opened.context.ca_memoryReload = true;
	opened.fail();
	assert.deepEqual(opened.searches, ['sonarr'], 'a waiting search is not sent before a reload');
}
/* A term typed during a Docker Hub search waits for its answer. */
{
	const opened = openPage(), terms = () => opened.running.map(request => request.options.filter);
	opened.context.data.docker = 'searching docker';
	opened.type('nginx');
	opened.type('redis');
	assert.deepEqual(terms(), ['nginx'], 'only one Docker Hub search runs at a time');
	opened.answer('search_dockerhub');
	assert.deepEqual(terms(), ['redis'], 'the term typed during a Docker Hub search is searched next');
}
/* A Docker Hub search that failed can be repeated, also with the term of the search before it. */
{
	const opened = openPage();
	opened.type('nginx');
	opened.finish();
	opened.context.dockerSearch();
	opened.fail('search_dockerhub');
	opened.context.clickIgnore();
	opened.type('nginx');
	assert.deepEqual(opened.running.map(request => request.options.action), ['search_dockerhub'], 'the same Docker Hub search runs again');
}
/* A late Docker Hub answer leaves the term that waits for a running search alone. */
{
	const opened = openPage();
	opened.context.data.docker = 'searching docker';
	opened.type('nginx');
	opened.context.caLeaveDockerMode();
	opened.context.doSearch(false, 'sonarr');
	opened.type('plex');
	opened.answer('search_dockerhub');
	opened.finish();
	assert.deepEqual(opened.searches, ['sonarr', 'plex'], 'the waiting term is searched after a late Docker Hub answer');
}
console.log('PASS: a search that was left or failed does not block the next one');
