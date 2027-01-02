// Run with: node tests/test_search_clear_view.cjs
// Clearing a search never leaves its results on screen, and a search never replaces a view that was opened after it.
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
const functions = [
	...['doSearch', 'clearSearchBox', 'caShowInApps', 'initDockerSearch', 'caSearchDockerHub', 'dockerConvert', 'dockerSearch', 'caLeaveDockerMode', 'awesompleteSearch', 'getContent', 'changeCategory',
		'previousApps', 'getPrevApps', 'pinnedApps', 'pins', 'changeSortOrder', 'appStore', 'updateContent', 'initializeAppStore', 'caForgetSuggestions'].map(name => read(page, name)),
	...['caNextListRequest', 'hideMultiInstall', 'caSearchWithSortOrder'].filter(name => name !== 'caSearchWithSortOrder' || helpers.includes(`function ${name}(`)).map(name => read(helpers, name)),
	clicks,
].join('\n');

/* The menu of skin.html: name, classes, category, the parent of its submenu, and whether it is a submenu itself. */
const MENU = [
	['Home', 'startupButton caMenuItem', 'new'],
	['Recent', 'caMenuItem caHomeSectionItem', undefined, 'home'],
	['Installed parent', 'caMenuItem sectionMenu', 'installed_apps'],
	['Installed', 'caMenuItem sectionMenu caCategoryAll', 'installed_apps', 'installed'],
	['Installed Docker', 'caMenuItem sectionMenu', 'inst_docker', 'installed'],
	['Previous parent', 'caMenuItem sectionMenu', 'previous_apps'],
	['Pinned', 'caMenuItem sectionMenu caPinnedMenu', 'pinned_apps'],
	['Favourites', 'caMenuItem sectionMenu favouriteRepo', 'favourite_repos'],
	['Media parent', 'categoryMenu caMenuItem', 'MediaApp:'],
	['Media', 'categoryMenu caMenuItem caCategoryAll', 'MediaApp:', 'media'],
	['Photos', 'categoryMenu caMenuItem', 'MediaApp:Photos', 'media'],
	['Backup', 'categoryMenu caMenuItem', 'Backup:'],
	['All Apps', 'categoryMenu caMenuItem allApps', 'All'],
	['Repositories', 'categoryMenu caMenuItem caRepositoryMenu', 'repos'],
];
const PARENTS = { Home: 'home', 'Installed parent': 'installed', 'Previous parent': 'previous', 'Media parent': 'media' };
const VIEWS = { 'installed_apps': 'Installed', 'inst_docker': 'Installed Docker', 'MediaApp:': 'Media', 'MediaApp:Photos': 'Photos', 'Backup:': 'Backup', repos: 'Repositories', '': 'All Apps' };

/* The real click handlers and the real functions they call, on a small page. Requests wait until they are answered. */
function openPage() {
	const node = (name, classes, attrs = {}) => ({ name, classes: new Set(classes.split(' ')), attrs, value: '' });
	const nodes = MENU.map(([name, classes, category, sub]) => Object.assign(node(name, classes, { 'data-category': category, 'data-des': classes.includes('caHomeSectionItem') ? name : undefined, 'data-cat': 'All', 'data-sortby': 'FirstSeen' }), { sub }));
	const menu = nodes.slice();
	nodes.push(node('sort by name', 'sortIcons enabledIcon'), node('sort by date', 'sortIcons'), node('searchBox', ''), node('caInlineSearchBox', ''),
		node('clear', 'caInlineSearchClear'), node('link', 'ca_repoSearchPopUp', { 'data-repository': 'radarr' }), node('hub link', 'ca_searchDockerHub', { 'data-search': 'plex' }), node('hub install', 'ca_dockerInstall', { 'data-repo': 'me/app', 'data-description': '{"a":1}' }), node('Search', 'searchModalQueryBtn'), node('modal clear', 'searchModalClearBtn'), node('body', ''),
		node('alert', ''), node('diff', 'ca_hide'), node('sidebar', 'sidenav'), node('mobile menu', 'mobileMenu'));
	nodes.find(n => n.name === 'diff').id = 'caDiffView';
	nodes[menu.length].id = 'defaultSort';
	for (const name of ['searchBox', 'caInlineSearchBox']) nodes.find(n => n.name === name).id = name;
	const matches = (n, selector) => String(selector).split(',').some(part => {
		part = part.trim();
		if (part === 'body') return n.name === 'body';
		if (/[\s>:]/.test(part.replace(/\[[^\]]*\]/g, ''))) return false;
		const attr = part.match(/\[([\w-]+)='([^']*)'\]/), bare = part.replace(/\[[^\]]*\]/g, '');
		if (attr && n.attrs[attr[1]] !== attr[2]) return false;
		const names = bare.match(/[.#][\w-]+/g) || [];
		return names.length > 0 && names.every(name => name[0] === '#' ? n.id === name.slice(1) : n.classes.has(name.slice(1)));
	});
	const handlers = [];
	let timer = null, focused = null, screen = 'Home', running = [], searches = [];
	const wrap = list => {
		const set = {
			length: list.length,
			each(callback) { list.forEach((n, i) => callback.call(n, i, n)); return self; },
			get: () => list,
			hasClass: name => list.some(n => n.classes.has(name)),
			addClass(names) { list.forEach(n => names.split(' ').forEach(name => n.classes.add(name))); return self; },
			removeClass(names) { list.forEach(n => names.split(' ').forEach(name => n.classes.delete(name))); return self; },
			toggleClass(name, on) { list.forEach(n => n.classes[on ? 'add' : 'delete'](name)); return self; },
			val(value) { if (value === undefined) return list.length ? list[0].value : undefined; list.forEach(n => { n.value = value; }); return self; },
			attr(name, value) { if (value !== undefined) return self; return list.length ? list[0].attrs[name] : undefined; },
			/* As in jQuery, data() changes text that looks like another type. */
			data(name) { const value = list.length ? list[0].attrs['data-' + name] : undefined; try { return JSON.parse(value); } catch { return value; } },
			first: () => wrap(list.slice(0, 1)),
			filter: test => wrap(list.filter(n => typeof test === 'function' ? test.call(n) : matches(n, test))),
			not: selector => wrap(list.filter(n => !matches(n, selector))),
			next: selector => wrap(list.filter(n => PARENTS[n.name] && selector === '.subCategory').map(n => ({ name: 'submenu', classes: new Set(['subCategory']), attrs: {} }))),
			is: test => test === ':focus' && list.includes(focused),
			text: () => '',
			on(events, selector, callback) {
				if (typeof selector === 'function') events.split(' ').forEach(event => handlers.push({ event, on: list, callback: selector }));
				else if (callback) events.split(' ').forEach(event => handlers.push({ event, selector, callback, inMenu: !list.length }));
				return self;
			},
			click(callback) { return callback ? set.on('click', callback) : set.trigger('click'); },
			keydown: callback => set.on('keydown', callback),
			trigger(event) { list.forEach(n => fire(n, event)); return self; },
		};
		const self = new Proxy(set, { get: (target, key) => key in target ? target[key] : /^\d+$/.test(String(key)) ? list[key] : typeof key === 'symbol' ? undefined : () => key === 'closest' || key === 'parent' || key === 'find' || key === 'children' || key === 'prev' ? wrap([]) : self });
		return self;
	};
	/* As in the browser: handlers of the element itself come first, then those of the menu, then those of the page, until one stops the event. */
	function fire(n, event, extra) {
		let stopped = false;
		if (event === 'focus') focused = n;
		const e = Object.assign({ type: event, target: n, preventDefault() {}, stopPropagation() { stopped = true; } }, extra);
		const hits = handlers.filter(h => h.event === event && (h.on ? h.on.includes(n) : matches(n, h.selector)));
		for (const level of [h => h.on, h => !h.on && h.inMenu, h => !h.on && !h.inMenu])
			if (!stopped) hits.filter(level).forEach(h => h.callback.call(n, e));
	}
	const $ = target => typeof target === 'string' ? wrap(nodes.filter(n => matches(n, target))) : Array.isArray(target) ? wrap(target) : target && target.classes ? wrap([target]) : target && target.get ? target : wrap([]);
	$.find = selector => nodes.filter(n => matches(n, selector));
	$.trim = value => String(value).trim();
	const named = name => { const n = nodes.find(n => n.name === name); assert.ok(n, `${name} is on the page`); return n; };
	/* What the server draws. Like the server, display_content gives the list that was made last. */
	let list = 'Home';
	function answerOf(options) {
		if (options.action === 'getCategoriesPresent') return ['Backup:', 'All'];
		if (options.action === 'get_content') list = options.filter ? `results for ${options.filter}` + (options.category ? ` in ${VIEWS[options.category]}` : '') : options.category === 'NONE' ? 'Home' : VIEWS[options.category || ''];
		if (options.action === 'previous_apps') list = options.filter === 'docker' ? 'Installed Docker' : 'Installed';
		if (options.action === 'pinnedApps') list = 'Pinned';
		if (options.action === 'favouriteApps') list = 'Favourites';
		if (options.action === 'showInApps') list = 'one app';
		if (options.action === 'search_dockerhub') list = `Docker Hub for ${options.filter}`;
		return { display: list, name: options.action === 'showInApps' ? 'One App' : undefined };
	}
	function post(options, callback) {
		const failed = [], always = [];
		const request = { readyState: 1, options, fail(run) { failed.push(run); return request; }, always(run) { always.push(run); return request; },
			end() { running.splice(running.indexOf(request), 1); request.readyState = 4; const result = answerOf(options); if (callback) callback(result); always.forEach(run => run()); },
			lose() { running.splice(running.indexOf(request), 1); request.readyState = 0; failed.concat(always).forEach(run => run()); } };
		running.push(request);
		if (options.action === 'get_content' && options.filter) searches.push(options.filter);
		return request;
	}
	const context = {
		$, post, postNoSpin: post, dockerNotEnabled: false, searchBoxAwesomplete: null, inlineSearchAwesomplete: null, startupTemplateURL: '', startupSearch: '',
		data: { searchEpoch: 0, searchInProgress: false, committedSearchFilter: '' }, console,
		document: { addEventListener() {}, getElementById: () => null, body: {} }, navigator: {}, matchMedia: () => ({ addEventListener() {} }), stripTags: value => value, getMaxPerPage: () => 12,
		setInterval() {}, clearTimeout(id) { if (id === timer) timer = null; }, setTimeout(callback) { timer = { callback }; return timer; },
		caLocalGet: () => null, cssVar: () => '',
		/* As at the end of the real one: Home is marked when nothing else is. */
		updateDisplay(cards) { screen = cards; if (!menu.some(n => n.classes.has('selectedMenu'))) named('Home').classes.add('selectedMenu'); },
	};
	context.window = context;
	for (const name of functions.match(/\b(?:ca[A-Z]\w*|[a-z]+[A-Z]\w*)\b/g))
		if (!(name in context) && !functions.includes(`function ${name}(`) && !functions.includes(`window.${name} =`) && !(name in globalThis)) context[name] = () => {};
	vm.createContext(context);
	vm.runInContext(functions, context);
	context.caInitializeClickHandlers();
	context.caInitializeEventHandlers();
	const opened = {
		context, searches, running,
		screen: () => screen,
		selected: () => menu.filter(n => n.classes.has('selectedMenu')).map(n => n.name).join(),
		click(name) { fire(named(name), 'click'); return opened; },
		answer(action) { const request = running.find(request => request.options.action === action); assert.ok(request, `${action} is running`); request.end(); return opened; },
		fail(action) { const request = running.filter(request => request.options.action === action).pop(); assert.ok(request, `${action} is running`); request.lose(); return opened; },
		finish() { while (running.length) running[0].end(); return opened; },
		open(name) { return opened.click(name).finish(); },
		write(text) { const box = named('caInlineSearchBox'); box.value = text; fire(box, 'input'); return opened; },
		wait() { const due = timer; timer = null; if (due) due.callback(); return opened; },
		type(text) { return opened.write(text).wait(); },
		search(text) { context.doSearch(false, text); return opened; },
		boxes: () => [named('searchBox').value, named('caInlineSearchBox').value].join(),
		unsort() { nodes.forEach(n => { if (n.classes.has('sortIcons')) { n.classes.delete('enabledIcon'); n.classes.add('startupMore'); } }); return opened; },
		named, fire,
	};
	named('Home').classes.add('selectedMenu');
	return opened;
}
/* The view, its menu item and both boxes after the search is cleared. */
const state = opened => ({ screen: opened.screen(), selected: opened.selected(), boxes: opened.boxes(), search: !!(opened.context.data.searchActive || opened.context.data.committedSearchFilter) });
const cleared = view => ({ screen: view, selected: view, boxes: ',', search: false });

/* The view before the first search comes back, however that search was started. */
const starts = {
	'a typed search': opened => opened.type('radarr').finish(),
	'a search from a link': opened => opened.click('link').finish(),
	'a search started directly': opened => opened.search('radarr').finish(),
	'a search limited to names': opened => { opened.context.doSearch(false, 'radarr', false); opened.finish(); },
	'one app shown from its link': opened => { opened.context.caShowInApps('https://example.com/app.xml'); opened.finish(); },
};
const clears = { 'the clear X': 'clear', 'the Clear Search menu item': 'Home', 'the clear button of the mobile search': 'modal clear' };
for (const view of ['Home', 'Installed', 'Installed Docker', 'Pinned', 'Photos', 'Media', 'Backup', 'All Apps', 'Repositories']) {
	for (const [start, search] of Object.entries(starts)) {
		for (const typed of [false, true]) {
			for (const [button, name] of Object.entries(clears)) {
				const opened = openPage();
				if (view !== 'Home') opened.open(view);
				assert.equal(opened.screen(), view, `${view} is on screen first`);
				search(opened);
				if (typed) opened.type('plex').finish();
				assert.equal(opened.screen(), typed ? 'results for plex' : start.startsWith('one app') ? 'one app' : 'results for radarr', 'the results are on screen');
				opened.named('body').classes.add('ca_searchModalOpen');
				opened.open(name);
				assert.deepEqual(state(opened), cleared(view), `${button} brings back ${view} after ${start}${typed ? ' and then a typed one' : ''}`);
			}
		}
	}
}
/* ESC does what the clear X does while the cursor is in the box, and nothing otherwise. */
for (const view of ['Home', 'Installed', 'Backup']) {
	const escape = opened => { opened.fire(opened.named('body'), 'keydown', { which: 27 }); return opened; };
	const opened = openPage();
	if (view !== 'Home') opened.open(view);
	opened.type('plex').finish();
	assert.equal(escape(opened).finish().screen(), 'results for plex', 'ESC leaves the results alone when the cursor is not in the box');
	opened.fire(opened.named('caInlineSearchBox'), 'focus');
	assert.deepEqual(state(escape(opened).finish()), cleared(view), `ESC in the box brings back ${view}`);
	escape(opened);
	assert.equal(opened.running.length, 0, 'ESC in the empty box loads nothing');
	escape(opened.write('sonarr')).wait().finish();
	assert.deepEqual([opened.searches, opened.boxes()], [['plex'], ','], 'a term cleared with ESC right after typing is not searched');
}
/* Whatever is open on top of the page takes ESC first. */
for (const [what, name, on, off] of [['an alert', 'alert', 'showSweetAlert'], ['the diff view', 'diff', '', 'ca_hide'], ['the sidebar', 'sidebar', 'sidenavShow'], ['the mobile menu', 'mobile menu', 'menuShowing']]) {
	const opened = openPage().type('plex').finish();
	opened.fire(opened.named('caInlineSearchBox'), 'focus');
	const classes = opened.named(name).classes;
	if (on) classes.add(on);
	if (off) classes.delete(off);
	opened.fire(opened.named('body'), 'keydown', { which: 27 });
	assert.deepEqual([opened.finish().screen(), opened.boxes()], ['results for plex', 'plex,plex'], `ESC leaves the search alone while ${what} is open`);
}
/* Only spaces is an empty box, and has no clear X. */
{
	const opened = openPage().open('Installed').type('plex').finish();
	opened.context.initDockerSearch();
	opened.finish().type('   ');
	opened.fire(opened.named('caInlineSearchBox'), 'focus');
	opened.fire(opened.named('body'), 'keydown', { which: 27 });
	assert.equal(opened.finish().screen(), 'Docker Hub for plex', 'ESC does not leave Docker Hub when the box has only spaces');
}
/* Emptying the box by hand does the same. */
{
	const opened = openPage().open('Installed').search('radarr').finish().type('plex').finish().type('').finish();
	assert.deepEqual(state(opened), cleared('Installed'), 'emptying the box brings back Installed after a search that was not typed');
}
/* Favourite Repo is a menu item, so the view before it was left. */
for (const typed of [false, true]) {
	for (const unsorted of [false, true]) {
		const opened = openPage().open('Installed');
		if (unsorted) opened.unsort();
		opened.open('Favourites');
		assert.equal(opened.screen(), 'Favourites', 'the apps of the favourite repositories are on screen');
		if (typed) opened.type('plex').finish().open('clear');
		assert.deepEqual(state(opened), cleared('Favourites'), `${typed ? 'clearing a typed search brings back Favourite Repo' : 'Favourite Repo is not a search'}${unsorted ? ' without a sort order' : ''}`);
	}
}
/* A category opened inside the results is where the user was last. */
{
	const opened = openPage().open('Installed').type('plex').finish().open('Backup');
	assert.equal(opened.screen(), 'results for plex in Backup', 'a category shows the results in it');
	opened.type('sonarr').finish().open('clear');
	assert.deepEqual(state(opened), cleared('Backup'), 'clearing the next search brings back that category without the old term');
}
/* A Home section has no category of its own. */
for (const typed of [false, true]) {
	const opened = openPage().open('Recent').click('link').finish();
	if (typed) opened.type('plex').finish();
	assert.equal(opened.screen(), typed ? 'results for plex' : 'results for radarr', 'the results are on screen');
	opened.open('clear');
	assert.deepEqual(state(opened), { screen: 'All Apps', selected: 'Recent', boxes: ',', search: false }, `clearing brings back the Home section after a search from a link${typed ? ' and then a typed one' : ''}`);
}
{
	const opened = openPage().open('Installed').type('radarr').finish().open('Recent').type('plex').finish().open('clear');
	assert.deepEqual([opened.screen(), opened.selected()], ['All Apps', 'Recent'], 'clearing brings back a Home section that was opened from the results');
}
/* Repositories opened inside the results. The item it was opened from stays selected beside it. */
{
	const opened = openPage().open('Installed').type('plex').finish();
	opened.named('Repositories').classes.delete('caMenuDisabled');
	opened.open('Repositories').type('sonarr').finish().open('clear');
	assert.deepEqual(state(opened), cleared('Repositories'), 'clearing brings back Repositories when it was opened inside the results');
}
/* A parent item or a disabled item opens nothing, so the view before the search is still known. */
for (const name of ['Previous parent', 'Photos']) {
	const opened = openPage().open('Installed').type('plex').finish().click(name).open('clear');
	assert.deepEqual(state(opened), cleared('Installed'), `clearing brings back Installed after a click on ${name}, which opens nothing`);
}
/* Results without a known view before them, as after a page reload. */
for (const allResults of [undefined, true]) {
	const opened = openPage().type('plex').finish();
	opened.context.caInlineSearchClearSnapshot();
	opened.context.doSearch(false, allResults ? 'plex' : 'radarr', allResults);
	opened.finish().open('clear');
	assert.deepEqual(state(opened), cleared('Home'), `clearing goes Home when the view before the search is not known${allResults ? ', also after More Results' : ''}`);
}
/* A menu item that can no longer be opened. */
{
	const opened = openPage().open('Installed Docker').type('plex').finish();
	opened.named('Installed Docker').classes.add('caMenuDisabled');
	opened.open('clear');
	assert.deepEqual(state(opened), cleared('Home'), 'clearing goes Home when the view before the search has nothing in it any more');
}
/* Docker Hub results. */
{
	const opened = openPage().open('Installed').type('plex').finish();
	opened.context.initDockerSearch();
	opened.finish();
	assert.equal(opened.screen(), 'Docker Hub for plex', 'the Docker Hub results are on screen');
	opened.open('clear');
	assert.deepEqual(state(opened), cleared('Installed'), 'clearing Docker Hub results brings back Installed');
}
/* The Install button of a Docker Hub card sends its text as it is. */
{
	const opened = openPage().click('hub install');
	assert.deepEqual({ ...opened.running[0]?.options }, { action: 'convert_docker', repo: 'me/app', hubDescription: '{"a":1}' }, 'Install on a Docker Hub card sends the image and the description');
}
/* Search Docker Hub in the sidebar of an app, from any view. */
for (const view of ['Home', 'Installed', 'Pinned', 'Photos', 'All Apps']) {
	const opened = openPage();
	if (view !== 'Home') opened.open(view);
	opened.open('hub link');
	assert.deepEqual([opened.screen(), opened.boxes()], ['Docker Hub for plex', 'plex,plex'], `the sidebar of an app in ${view} searches Docker Hub for its image`);
	opened.type('sonarr').finish();
	assert.equal(opened.screen(), 'Docker Hub for sonarr', 'typing keeps searching Docker Hub');
	opened.open('clear');
	assert.deepEqual(state(opened), cleared(view), `clearing it brings back ${view}`);
}
{
	const opened = openPage().open('Installed').type('radarr').finish().open('hub link').open('clear');
	assert.deepEqual(state(opened), cleared('Installed'), 'clearing it after a search brings back the view before that search');
}
for (const [what, start] of Object.entries({ 'a search': opened => opened.search('radarr'), 'the Installed list': opened => opened.click('Installed') })) {
	const opened = openPage().open('Backup');
	start(opened);
	opened.click('hub link').finish();
	assert.equal(opened.screen(), 'Docker Hub for plex', `${what} that was still loading does not replace the Docker Hub results`);
}
/* A second search from the same page starts from the view that is on screen then. */
{
	const opened = openPage().open('Installed').search('radarr').finish().open('clear').open('Backup').search('plex').finish().open('clear');
	assert.deepEqual(state(opened), cleared('Backup'), 'the view before an older search is forgotten');
}

/* Without a sort order, a search first asks for one. A view opened during that request stays. */
const waiting = {
	'a repository link': opened => opened.click('link'),
	'the search button': opened => { opened.named('body').classes.add('ca_searchModalOpen'); opened.named('searchBox').value = 'radarr'; opened.click('Search'); },
	'Enter in the search box': opened => { opened.named('searchBox').value = 'radarr'; opened.fire(opened.named('searchBox'), 'keydown', { which: 13 }); },
	'a suggestion': opened => { opened.named('searchBox').value = 'radarr'; opened.context.awesompleteSearch(); },
	'the box': opened => opened.type('radarr'),
	'the box, with another term waiting': opened => opened.type('sonarr').type('radarr'),
};
for (const [from, start] of Object.entries(waiting)) {
	{
		const opened = openPage().open('Recent').unsort();
		start(opened);
		assert.deepEqual([opened.searches, opened.running.map(request => request.options.action)], [[], ['defaultSortOrder']], `a search from ${from} waits for the sort order`);
		opened.finish();
		assert.equal(opened.screen(), 'results for radarr', `a search from ${from} is shown after the sort order arrived`);
	}
	for (const view of ['Home', 'Installed', 'Pinned', 'Favourites', 'Backup', 'All Apps', 'Recent']) {
		const opened = openPage().open(view === 'Recent' ? 'Home' : 'Recent').unsort();
		start(opened);
		opened.click(view).finish();
		assert.deepEqual([opened.searches, opened.screen(), opened.selected()], [[], view === 'Recent' ? 'All Apps' : view, view], `${view} stays on screen when it is opened right after a search from ${from}`);
		opened.type('plex').finish();
		assert.equal(opened.screen(), 'results for plex', 'and typing searches again');
	}
	/* The latest search wins. A term that waits in the box is searched after it. */
	if (from.includes('waiting')) continue;
	const opened = openPage().open('Recent').unsort();
	start(opened);
	opened.search('plex').finish();
	assert.equal(opened.screen(), 'results for plex', `a newer search is not replaced by one from ${from}`);
}
/* The other way round: a search started while a view waits for its own sort order is not given up for that view. */
for (const [from, start] of Object.entries(waiting)) {
	for (const view of ['Installed', 'Pinned', 'Favourites', 'Backup', 'Repositories']) {
		const opened = openPage().open('Recent').unsort().click(view);
		assert.deepEqual(opened.running.map(request => request.options.action), ['defaultSortOrder'], `${view} waits for the sort order`);
		start(opened);
		opened.finish();
		assert.deepEqual([opened.screen(), opened.selected()], ['results for radarr', 'All Apps'], `a search from ${from} is shown when it was started right after ${view} was opened`);
		opened.type('plex').finish();
		assert.equal(opened.screen(), 'results for plex', 'and typing searches again');
	}
}
/* Of two searches that both wait for the sort order, the newer one wins. */
for (const [name, start, term] of [
	['a term typed after a repository link', opened => opened.click('link').type('plex'), 'plex'],
	['a suggestion picked after a repository link', opened => { opened.click('link'); opened.named('searchBox').value = 'plex'; opened.context.awesompleteSearch(); }, 'plex'],
	['a repository link clicked after a term was typed', opened => opened.type('plex').click('link'), 'radarr'],
]) {
	const opened = openPage().open('Recent').unsort();
	start(opened);
	opened.finish();
	assert.deepEqual([opened.searches, opened.screen()], [[term], `results for ${term}`], `${name} is the only search`);
	opened.type('sonarr').finish();
	assert.equal(opened.screen(), 'results for sonarr', 'and typing searches again');
}
/* A search that waits for a list is not given up for a second one, which is refused while it runs. */
{
	const opened = openPage().open('Installed').click('Recent').answer('changeSortOrder').search('plex').click('link').finish();
	assert.deepEqual([opened.searches, opened.screen()], [['plex'], 'results for plex'], 'a link clicked while a search waits for a list does not end that search');
	opened.open('Recent').unsort().search('plex').answer('get_content').click('link').finish();
	assert.equal(opened.screen(), 'results for radarr', 'a link clicked just before a search ends is searched');
}
/* A typed term that was given up for a link can be typed again when the request of the link fails. */
{
	const opened = openPage().open('Recent').unsort().type('plex').click('link').fail('defaultSortOrder').finish().type('plex').finish();
	assert.equal(opened.screen(), 'results for plex', 'the same term is searched again after the link that replaced it failed');
}
/* The late sort order of an older search does not disturb a newer one and the term that waits for it. */
{
	const opened = openPage().open('Recent').unsort().click('link').search('plex').type('sonarr').answer('defaultSortOrder').finish();
	assert.deepEqual([opened.searches, opened.screen()], [['plex', 'sonarr'], 'results for sonarr'], 'the waiting term is searched after the newer search');
}
/* A search that was cleared is not sent, also when the view that is loaded instead does not take a number yet. */
{
	const opened = openPage().open('Recent').unsort().click('link');
	opened.context.clearSearchBox();
	opened.finish();
	assert.deepEqual(opened.searches, [], 'a search from a link that was cleared before the sort order arrived is not sent');
}
/* A term typed after a category was opened is not lost to the late sort order of the term before it. */
{
	const opened = openPage().open('Recent').unsort().type('plex').click('Backup').type('radarr').finish();
	assert.deepEqual([opened.searches, opened.screen()], [['radarr'], 'results for radarr'], 'the newest of two terms is searched, with a category opened between them');
}
/* The same with the same term twice: the late answer belongs to the first one only. */
{
	const opened = openPage().open('Recent').unsort().type('plex').click('Backup').type('plex').finish();
	assert.deepEqual([opened.searches, opened.screen()], [['plex'], 'results for plex'], 'a term typed again after a category was opened is searched');
}
/* The late answer of a term that was left for a category does not count as a search. */
{
	const opened = openPage().open('Recent').unsort().type('plex').click('Backup').finish().write('x').type('');
	assert.deepEqual([opened.running.length, opened.screen()], [0, 'Backup'], 'emptying the box before anything was searched loads nothing again');
}
/* A category that takes the typed term with it does not leave the box waiting. */
{
	const opened = openPage().type('sonarr').finish().open('Recent').unsort().type('radarr').click('Backup').finish();
	assert.equal(opened.screen(), 'results for radarr in Backup', 'a category opened during the sort order request shows the term in it');
	opened.type('plex').finish();
	assert.equal(opened.screen(), 'results for plex', 'and typing searches again');
}
/* Clearing the box during that request, also when no menu item is selected that could be opened again. */
for (const selected of [true, false]) {
	const opened = openPage().open('Recent').unsort();
	if (!selected) opened.named('Recent').classes.delete('selectedMenu');
	opened.type('radarr').click('clear').finish();
	assert.deepEqual([opened.searches, opened.boxes()], [[], ','], `a search that was cleared before the sort order arrived is not sent${selected ? '' : ', without a selected menu item'}`);
}
/* A category opened before the typed term is searched. */
{
	const opened = openPage().open('Installed').write('plex').click('Backup').wait().finish();
	assert.deepEqual([opened.searches, opened.screen(), opened.boxes()], [[], 'Backup', ','], 'a term typed just before a category is opened is not searched');
}
console.log('PASS: clearing a search brings back a real view, and a search does not replace a newer view');
