// The search box, page size, installing a plugin and the favourite repository.
const assert = require('node:assert/strict');
const {test} = require('node:test');
const {load, element, plain, runTimers} = require('./page_sandbox.cjs');

function searchPage(text, classes = ['fa-search'], more = {}) {
	const elements = {'#searchBox': [element({value: text})], '#searchButton': [element({classes})], '.dockerSearch': [element()], '.category': [element()]};
	const page = load(['doSearch', 'clearSearchBox'], elements, {dockerNotEnabled: false, ...more});
	page.answers.getCategoriesPresent = [];
	return page;
}
test('a search sends the text without tags and spaces around it', () => {
	const page = searchPage('  <b>home</b> assistant ');
	page.doSearch(false);
	assert.deepEqual(plain(page.requests.map(request => request.action)), ['get_content', 'getCategoriesPresent']);
	assert.equal(page.requests[0].filter, 'home assistant');
	assert.equal(page.elements['#searchBox'][0].value, 'home assistant');
	assert.equal(page.elements['.category'][0].html, 'Search for home assistant');
	assert.deepEqual([page.data.searchActive, page.data.searchInProgress], [true, false]);
	assert.deepEqual([...page.elements['#searchButton'][0].classes], ['fa-remove'], 'The button now clears the search');
});
test('an empty search does nothing', () => {
	const page = searchPage('   ');
	page.doSearch(false);
	assert.equal(page.requests.length, 0);
	assert.equal(page.data.searchInProgress, false);
});
test('a second search waits for the first', () => {
	const page = searchPage('plex');
	page.data.searchInProgress = true;
	page.doSearch(false);
	assert.equal(page.requests.length, 0);
});
test('a search from a link replaces the text', () => {
	const page = searchPage('old');
	page.doSearch(false, 'new');
	assert.equal(page.requests[0].filter, 'new');
});
test('the button clears a search', () => {
	const page = searchPage('plex', ['fa-remove']);
	page.doSearch(true);
	assert.equal(page.elements['#searchBox'][0].value, '');
	assert.equal(page.requests.length, 0);
	assert.ok(page.calls.some(call => call[0] === 'updateContent'), 'The home page is shown again');
	assert.deepEqual([page.data.searchFlag, page.data.searchInProgress], [false, false]);
});
test('Docker Hub is offered when Docker runs, but not for a repository', () => {
	const visible = (text, dockerNotEnabled) => {
		const page = searchPage(text, ['fa-search'], {dockerNotEnabled});
		page.doSearch(false);
		return page.elements['.dockerSearch'][0].visible;
	};
	assert.equal(visible('plex', false), true);
	assert.equal(visible('plex', true), false);
	assert.equal(visible("Bob's Repository", false), false);
});

test('the page sizes, with a mark at the current one', () => {
	const page = load(['getPerPageOpts'], {}, {changeMax(size) { page.calls.push(['changeMax', size]); }});
	for (const current of [24, '24']) {
		const options = page.getPerPageOpts(current);
		assert.deepEqual(plain(options.map(option => option.icon)), [' ', 'ca_fa-checkmark', ' ', ' ']);
		assert.equal(options[3].text, '96 Results Per Page');
	}
	page.getPerPageOpts(12)[2].action();
	assert.deepEqual(page.calls, [['changeMax', 48]]);
});
test('a new page size shows the first page again, but not on the home page', () => {
	for (const [status, home, expected] of [['updated', false, 1], ['same', false, 0], ['updated', true, 0]]) {
		let shown = 0;
		const page = load(['changeMax', 'getPerPageOpts'], {'.startupButton': [element({classes: home ? ['selectedMenu'] : []})]}, {context: {attach() {}, destroy() {}}, changeSortOrder: () => shown++});
		page.answers.changeMaxPerPage = {status};
		page.data.currentpage = 5;
		page.changeMax(48);
		assert.deepEqual([shown, page.data.currentpage], [expected, expected ? 1 : 5], `${status}, home page: ${home}`);
	}
});

function installPage() {
	return load(['installPlugin', 'actuallyInstallPlugin', 'hidePluginPending'], {'.actionsButton': []});
}
test('install a plugin through the counting proxy', () => {
	const page = installPage();
	page.installPlugin('https://x/p.plg');
	assert.deepEqual(plain(page.tasks), [['plugin', 'plugin install {pluginProxy}https://x/p.plg', 'Install Plugin', '', 'OpenSidebarAndRefreshDisplay']]);
	assert.equal(page.data.deprecated, false);
});
test('an update does not go through the proxy', () => {
	const page = installPage();
	page.installPlugin('p.plg', true);
	assert.equal(page.tasks[0][1], 'plugin update p.plg');
});
test('a comment is shown before the install', () => {
	const page = installPage();
	page.installPlugin('https://x/p.plg', false, 'Read this');
	assert.equal(page.dialogs[0].text, 'Read this');
	assert.equal(page.tasks.length, 0);
	page.dialogs[0].answer(false);
	assert.equal(page.tasks.length, 0, 'Cancel installs nothing');
	page.dialogs[0].answer(true);
	assert.equal(page.tasks.length, 1);
});
test('the marks for deprecated and incompatible are not part of the address', () => {
	for (const comment of ['', 'Read this']) {
		const page = installPage();
		page.installPlugin('https://x/p.plg&deprecated&incompatible', false, comment);
		page.dialogs[0]?.answer(true);
		assert.equal(page.tasks[0][1], 'plugin install {pluginProxy}https://x/p.plg');
		assert.equal(page.data.deprecated, true);
	}
});
test('requirements are checked before an update', () => {
	const page = installPage();
	page.answers.checkRequirements = {met: ''};
	page.installPlugin('p.plg', true, 'Needs more', '/some/file');
	assert.equal(page.tasks.length, 0);
	assert.match(page.dialogs[0].title, /Requirements not met/);
	page.answers.checkRequirements = {met: true};
	page.installPlugin('p.plg', true, '', '/some/file');
	assert.equal(page.tasks.length, 1);
});
test('only one plugin at a time, with a way out when a flag was left behind', () => {
	const page = installPage();
	page.answers.checkPluginInProgress = {inProgress: 'true'};
	page.installPlugin('https://x/p.plg');
	assert.equal(page.tasks.length, 0);
	assert.match(page.dialogs[0].title, /already in progress/);
	page.dialogs[0].answer(false);
	assert.equal(page.requests.at(-1).action, 'clearPluginInstallFlag');
	page.answers.checkPluginInProgress = {inProgress: ''};
	runTimers(page);
	assert.equal(page.tasks.length, 1);
});

test('the button of a plugin or language is hidden while it installs', () => {
	const button = data => element({data});
	const buttons = [button({pluginurl: 'https://x/a.plg'}), button({pluginurl: 'https://x/b.plg'}), button({pluginurl: '', languagepack: 'fr_FR'})];
	const page = load(['hidePluginPending', 'hideLanguagePending'], {'.actionsButton': buttons});
	const visible = () => buttons.map(item => item.visible);
	page.hidePluginPending('https://x/a.plg&deprecated');
	assert.deepEqual(visible(), [false, true, true]);
	page.hidePluginPending('b.plg');
	assert.deepEqual(visible(), [false, false, true]);
	page.hideLanguagePending('lang-de_DE.xml');
	page.hideLanguagePending('');
	assert.deepEqual(visible(), [false, false, true]);
	page.hideLanguagePending('lang-fr_FR.xml');
	assert.deepEqual(visible(), [false, false, false]);
});

test('the menu shows if there is a favourite repository', () => {
	const item = element({classes: ['caMenuDisabled']});
	const page = load(['setFavRepoSearch'], {'.favouriteRepo': [item]});
	page.answers.getFavourite = {favourite: "Bob's Repository"};
	page.setFavRepoSearch();
	assert.deepEqual([[...item.classes], item.attr['data-repository']], [['caMenuEnabled'], "Bob's Repository"]);
	page.answers.getFavourite = {favourite: ''};
	page.setFavRepoSearch();
	assert.deepEqual([...item.classes], ['caMenuDisabled']);
});
test('pin and unpin', () => {
	const button = element({classes: ['unpinned'], html: 'Pin', data: {pinnedalt: 'Unpin'}});
	const menu = element({classes: ['caMenuDisabled']});
	const page = load(['pinApp'], {'.caPinnedMenu': [menu], ".pinnedCard[data-pindata='a/bPlex']": [element()]});
	page.answers.pinApp = {status: true};
	page.pinApp(button, 'a/b', 'Plex');
	assert.deepEqual(plain(page.requests[0]), {action: 'pinApp', repository: 'a/b', name: 'Plex'});
	assert.deepEqual([button.html, [...button.classes], [...menu.classes]], ['Unpin', ['pinned'], ['caMenuEnabled']]);
	page.answers.pinApp = {status: false};
	page.pinApp(button, 'a/b', 'Plex');
	assert.deepEqual([button.html, [...button.classes], [...menu.classes]], ['Pin', ['unpinned'], ['caMenuDisabled']]);
});
test('a blocked popup shows a warning for 10 seconds', () => {
	const page = load(['openNewWindow'], {}, {window: {open: () => null}});
	page.openNewWindow('https://x', '_blank');
	assert.equal(page.calls.filter(call => call[0] === 'addBannerWarning').length, 1);
	assert.equal(page.timers[0].delay, 10000);
	runTimers(page);
	assert.equal(page.calls.at(-1)[0], 'removeBannerWarning');
	page.calls.length = 0;
	page.window.open = () => ({closed: false});
	page.openNewWindow('https://x');
	assert.ok(!page.calls.some(call => call[0] === 'addBannerWarning'));
});

test('a Docker Hub result becomes a template, and an error is shown', () => {
	const opened = [];
	const page = load(['dockerConvert', 'myCloseAlert'], {}, {openNewWindow: url => opened.push(url)});
	page.answers.convert_docker = {xml: '/tmp/x.xml'};
	page.dockerConvert('1');
	page.dialogs[0].answer(false);
	assert.deepEqual(opened, ['/Apps/AddContainer?xmlTemplate=default:/tmp/x.xml']);
	page.answers.convert_docker = {error: 'Not there'};
	page.dialogs[0].answer(false);
	assert.equal(opened.length, 1);
	assert.equal(page.dialogs[1].title, 'Not there');
});
