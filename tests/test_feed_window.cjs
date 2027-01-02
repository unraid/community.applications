/* The window between the small feed landing and the full feed landing.
   Run with: node tests/test_feed_window.cjs   (needs php on the PATH)

   The production page functions run against the real backend while the full feed
   download is held open:
     1. CA is usable for the whole window.
     2. Nothing can be installed during the window, by any route.
     3. Installs work once the full feed lands, and stay blocked if it fails. */
const { assert } = require('./chatty.cjs');
const { tasksSource } = require('./load_tasks.cjs');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const {createSandbox, SOURCE} = require('./feed_window_sandbox.cjs');

const page = fs.readFileSync(path.join(SOURCE, 'Apps.page'), 'utf8');
const helpers = fs.readFileSync(path.join(SOURCE, 'javascript/helpers.js'), 'utf8');
function source(text, name) {
	const match = text.match(new RegExp(`^function ${name}\\([^]*?^}`, 'm'));
	assert.ok(match, `${name} must exist`);
	return match[0].replace(/<\?tr\(["']([^"']*)["']\);?\?>/g, '$1').replace(/<\?=_\('([^']*)'\);?\?>/g, '$1');
}

let passed = 0;
const failures = [];
async function check(name, fn) {
	console.log(`\n▶ Starting: ${name}`);
	try { await fn(); passed++; console.log(`  ✓ ${name}`); }
	catch (error) { failures.push(name); console.log(`  ✗ ${name}\n      ${error.message.split('\n').slice(0, 3).join('\n      ')}`); }
}

const PENDING = 'caFeedPending';
const stickyActions = html => html.slice(html.indexOf("<div class='popupStickyActions'>"));
const decode = html => html.replaceAll('&#039;', "'").replaceAll('&quot;', '"').replaceAll('&amp;', '&');
const cardsOf = result => result.display_data.cards.join('');

/** One browser tab: production page functions, real responses, no DOM. */
function openTab(sandbox, tabId) {
	const tab = {events: [], installs: [], posts: [], spinner: false, sidebar: '', selected: {docker: [], plugin: []}, errors: [], alerts: []};
	const chain = extra => new Proxy(extra || {}, {get: (target, key) => key in target ? target[key] : key === 'length' ? 0 : () => chain(extra)});
	const $ = selector => {
		if (selector === '<div>') return {html: html => ({find: () => ({first: () => ({length: html.includes('popupStickyActions') ? 1 : 0, markup: stickyActions(html)})})})};
		if (String(selector).includes(`.${PENDING}`)) return chain({length: tab.sidebar.includes(PENDING) ? 1 : 0, text(value) { tab.notice = value; }});
		if (String(selector).includes('.popupStickyActions')) return {replaceWith(actions) { tab.sidebar = actions.markup; }};
		return chain();
	};
	$.trim = text => (text || '').trim();
	$.each = (items, fn) => items.forEach((item, i) => fn(i, item));
	$.post = (url, options) => {
		const record = {action: options.action};
		tab.posts.push(record);
		record.response = sandbox.request(options);
		const api = {
			done(fn) { record.handled = record.response.then(fn).catch(error => tab.errors.push(error)); return api; },
			fail() { return api; },
			always(fn) { record.response.then(() => fn(), () => fn()); return api; },
		};
		return api;
	};
	const launch = kind => command => tab.installs.push(`${kind}: ${command}`);
	const ctx = vm.createContext({
		$, console, execURL: 'exec.php', postCount: 0, data: {tabId}, startupScreen: '', startupTemplateURL: '', startupSearch: '',
		tr: text => text, sprintf: text => text, makePlural: text => text, caDebug() {}, alert(text) { tab.errors.push(new Error(text)); },
		caLocalGet: () => '', caLocalSet() {}, caSessGet: () => '', caSessSet() {}, caSessRemove() {},
		clearSearchBox() {}, clearCategory() {}, disableSearch() {}, enableSearch() {}, closeSidebar() {}, saveState() {},
		mySpinner() { tab.spinner = true; }, myCloseSpinner() { tab.spinner = false; }, myCloseAlert() {},
		caRefreshInstallLogStatus() {}, caSyncSidenavBottomPadding() {}, populateAutoComplete() {}, getCategories() { tab.events.push('categories'); },
		getContent() { tab.events.push('content'); }, updateDisplay(html) { tab.events.push('error page'); tab.errorPage = html; },
		addBannerWarning() {}, getSelectedApps: () => tab.selected, installSort: () => 0, clearMultiInstall() {}, hidePluginPending() {},
		overrideSweetAlertConfirm() {}, caStopLiveStats() {},
		swal(options, confirm) { tab.alerts.push(options.title); tab.alertText = options.text; if (typeof confirm === 'function') confirm(true); },
		setTimeout: fn => fn(),
		ca_openDocker: launch('docker task'), ca_openPlugin: launch('plugin task'), openNewWindow: launch('template editor'),
	});
	ctx.window = ctx;
	vm.runInContext(tasksSource, ctx);
	vm.runInContext("String.prototype.basename = function() { return this.split('/').pop(); }; var caInstallBatch = null; var caReinstallChecking = false; var caFeedRetrying = false; var caFeedFailed = false;", ctx);
	for (const name of ['post', 'postNoSpin']) vm.runInContext(source(helpers, name), ctx);
	for (const name of ['caHydrateFullFeed', 'updateContent', 'installMulti', 'caShowFeedPending', 'caStartInstallBatch', 'installMultiPlugins', 'dockerConvert', 'installXML', 'popupInstallXML']) vm.runInContext(source(page, name), ctx);
	tab.ctx = ctx;
	tab.request = options => sandbox.request({tabId, ...options});
	/* Follow one page action through every request it chains, but not into ones the closed gate holds. */
	tab.settle = async from => {
		for (let i = from; i < tab.posts.length; i++) {
			const {action, handled} = tab.posts[i];
			if (action !== 'hydrateFullFeed' && action !== 'createXML') await handled;
		}
	};
	return tab;
}

async function bootstrap(sandbox, tabId) {
	const tab = openTab(sandbox, tabId);
	tab.ctx.updateContent(false, false);
	await tab.settle(0);
	return tab;
}
const pathOf = (cards, name) => {
	const match = cards.match(new RegExp(`data-apppath='([^']*)' data-appname='${name}'`));
	assert.ok(match, `${name} must have a card`);
	return decode(match[1]);
};

async function windowTest() {
	const sandbox = createSandbox();
	try {
		const tab = await bootstrap(sandbox, 'firsttab01');
		console.log('\nCA is usable while the full feed downloads');
		await check('the page draws its content, then asks for the full feed', async () => {
			assert.deepEqual(tab.events, ['content', 'categories'], `the page draws its content and then its categories ${tab.errorPage || ''}`);
			assert.deepEqual(tab.posts.map(post => post.action), ['force_update', 'hydrateFullFeed'], 'the small feed is requested first, then the full one');
		});
		const hydrate = tab.posts.find(post => post.action === 'hydrateFullFeed');
		assert.ok(hydrate, 'Cannot test the window: the full feed was never requested');
		await sandbox.until(sandbox.fullFeedRequested, 'the full feed download to start');
		await check('the background download leaves no spinner over the page', () => assert.equal(tab.spinner, false, 'no spinner is shown'));

		/* Both of these start first and are judged once everything else has been answered. */
		const secondTab = sandbox.request({action: 'force_update', tabId: 'secondtab1'});
		const all = await tab.request({action: 'get_content', category: '', maxPerPage: 12});
		const samplePath = pathOf(cardsOf(await tab.request({action: 'get_content', filter: 'SampleDocker', maxPerPage: 12})), 'SampleDocker');
		const early = openTab(sandbox, 'firsttab01');
		early.ctx.popupInstallXML(samplePath, 'default');
		const earlyInstall = early.posts.find(post => post.action === 'createXML');

		await check('All Apps lists cards', () => assert.equal(all.display_data.cards.length, 12, 'the first page has twelve cards'));
		await check('scrolling loads the next page', async () => {
			await tab.request({action: 'get_content', category: '', maxPerPage: 12});
			const next = await tab.request({action: 'display_content', pageNumber: 2, maxPerPage: 12});
			assert.ok(next.display_data.cards.length > 0, 'page two has cards');
			assert.notDeepEqual(next.display_data.cards, all.display_data.cards, 'page two shows other cards than page one');
		});
		await check('Home renders its sections', async () => {
			const home = await tab.request({action: 'get_content', category: 'NONE', startupDisplay: 'onlynew', maxPerPage: 12});
			assert.ok(!String(home.script).includes('caShowFatalReloadBanner'), `Home loads without a reload notice ${String(home.script).includes('caShowFatalReloadBanner') ? home.script : ''}`);
			assert.match(JSON.stringify(home), /ca_homeTemplates [^]*ca_holder/, 'Home has a section with cards');
		});
		await check('the category menu is built', async () => assert.match((await tab.request({action: 'get_categories'})).categories, /Backup/, 'the menu has the Backup category'));
		await check('a category filters the list', async () => {
			const cards = cardsOf(await tab.request({action: 'get_content', category: 'Backup:', maxPerPage: 12}));
			assert.match(cards, /Filler/, 'the Backup category lists its apps');
			assert.ok(!cards.includes('SampleDocker'), 'apps from other categories are left out');
		});
		await check('search finds an app', async () => {
			const cards = cardsOf(await tab.request({action: 'get_content', filter: 'SamplePlugin', maxPerPage: 12}));
			assert.match(cards, /data-appname='SamplePlugin'/, 'the searched plugin is in the results');
			assert.ok(!cards.includes('Filler'), 'other apps are not in the results');
		});
		await check('search suggestions load', async () => assert.match(JSON.stringify(await tab.request({action: 'populateAutoComplete'})), /sampledocker/i, 'SampleDocker is among the suggestions'));
		await check('sort order can be changed', async () => assert.ok(await tab.request({action: 'defaultSortOrder'}), 'the server answers the request'));
		await check('a repository profile opens', async () =>
			assert.match((await tab.request({action: 'getRepoDescription', repository: 'Example Repository'})).description, /Fixture repository/, 'the profile shows its description'));
		await check('an app can be pinned', async () => {
			await tab.request({action: 'pinApp', repository: 'example/sample:latest', name: 'SampleDocker'});
			assert.match(sandbox.read('boot/config/plugins/community.applications/pinned_appsV2.json'), /SampleDocker/, 'the pinned app is written to the flash drive');
		});
		const popups = {};
		for (const name of ['SampleDocker', 'SamplePlugin']) {
			const cards = cardsOf(await tab.request({action: 'get_content', filter: name, maxPerPage: 12}));
			popups[name] = {path: pathOf(cards, name)};
			popups[name].html = (await tab.request({action: 'getPopupDescription', appName: name, appPath: popups[name].path})).description;
			await check(`the ${name} sidebar opens with its details`, () => assert.match(popups[name].html, new RegExp(`${name} overview`), `the ${name} sidebar shows its overview`));
		}

		console.log('\nNothing can be installed while the full feed downloads');
		for (const [name, {html}] of Object.entries(popups)) {
			await check(`the ${name} sidebar shows the waiting notice and no action buttons`, () => {
				const actions = stickyActions(html);
				assert.match(actions, /Unavailable until feed downloads/, 'the waiting notice is shown');
				assert.doesNotMatch(actions, /actionsPopup|onclick/, 'no install or action button is shown');
			});
		}

		await tab.request({action: 'previous_apps', installed: 'false', filter: '', maxPerPage: 12});
		const previous = cardsOf(await tab.request({action: 'display_content', pageNumber: 1, maxPerPage: 12}));
		await check('Previous Apps lists the removed apps', () => {
			assert.match(previous, /data-appname='PreviousDocker'/, 'the removed container is listed');
			assert.match(previous, /data-appname='PreviousPlugin'/, 'the removed plugin is listed');
		});
		/* A route is closed if it is not offered, or if using it starts nothing. */
		async function routeIsClosed(offered, use) {
			if (!offered) return;
			const before = tab.installs.length, from = tab.posts.length;
			use();
			await tab.settle(from);
			const started = tab.installs.slice(before);
			assert.equal(started.length, 0, `started before the full feed arrived: ${started.join(', ').replaceAll(sandbox.root, '')}`);
			assert.equal(tab.alerts.at(-1), 'Unavailable until feed downloads', 'the user must be told why nothing happened');
		}
		const bulk = [['docker', 'PreviousDocker'], ['plugin', 'https://example.com/previous.plg']];
		for (const [type, name] of bulk) {
			await check(`Previous Apps cannot bulk install a ${type}`, () => {
				const box = (previous.match(/<input class='ca_multiselect'[^>]*>/g) || []).find(input => input.includes(`data-name='${name}'`));
				return routeIsClosed(box && !/\bdisabled\b/.test(box), () => {
					tab.selected = {docker: [], plugin: [], [type]: [name]};
					tab.ctx.installMulti();
				});
			});
		}
		const hub = decode(cardsOf(await tab.request({action: 'search_dockerhub', filter: 'hubapp', page: 1})));
		assert.match(hub, /hubuser\/hubapp/, 'The Docker Hub fixture must render');
		const button = hub.match(/ca_dockerInstall' data-repo='([^']*)' data-description='([^']*)'/);
		await check('a Docker Hub result cannot be installed', () => {
			return routeIsClosed(button, () => tab.ctx.dockerConvert(button[1], button[2]));
		});
		await check('an Install request sent early is still waiting, with no template written', () => {
			assert.ok(earlyInstall, 'createXML must have been posted');
			assert.equal(earlyInstall.response.settled, false, 'the early request has not been answered');
			assert.deepEqual(early.installs, [], 'the early request started no install');
			assert.equal(sandbox.has(path.relative(sandbox.root, samplePath)), false, 'no template file has been written');
		});
		const secondTabAnswered = secondTab.settled;
		await check('opening CA again in a second tab is not held up', () =>
			assert.ok(secondTabAnswered, 'force_update was still waiting after every other request had been answered'));

		/* Guards the checks above: they mean nothing if the window had already closed. */
		assert.equal(sandbox.fullFeedReady(), false, 'The full feed landed early, so the window was not tested');
		assert.equal(hydrate.response.settled, false, 'The background download ended early, so the window was not tested');

		console.log('\nInstalls work once the full feed arrives');
		tab.sidebar = popups.SampleDocker.html;
		Object.assign(tab.ctx.data, {sidebarappname: 'SampleDocker', sidebarapppath: popups.SampleDocker.path});
		const from = tab.posts.length;
		sandbox.openGate();
		await hydrate.handled;
		await check('the full feed is saved', async () => {
			assert.equal((await hydrate.response).status, 'ok', 'the background download reports success');
			assert.ok(sandbox.fullFeedReady(), 'the full feed is on disk');
		});
		await check('the open sidebar swaps the notice for a working Install button', async () => {
			await tab.settle(from);
			assert.ok(!tab.sidebar.includes(PENDING), 'the waiting notice is gone');
			assert.match(tab.sidebar, /actionsInstall/, 'the Install button is there');
			assert.match(decode(tab.sidebar), /popupInstallXML\(/, 'the Install button starts an install');
		});
		await check('the waiting Install request completes, using data only the full feed has', async () => {
			await earlyInstall.handled;
			assert.equal((await earlyInstall.response).status, 'ok', 'the early request is answered with success');
			assert.equal(early.installs.length, 1, 'the early request starts exactly one install');
			assert.match(early.installs[0], /AddContainer/, 'the install opens the AddContainer page');
			assert.match(sandbox.read(path.relative(sandbox.root, samplePath)), /Target="8080"/, 'the template has the port that only the full feed knows');
		});
		for (const [type, name] of bulk) {
			await check(`Previous Apps can bulk install a ${type}`, async () => {
				const before = tab.installs.length, at = tab.posts.length;
				tab.selected = {docker: [], plugin: [], [type]: [name]};
				tab.ctx.installMulti();
				await tab.settle(at);
				assert.equal(tab.installs.length, before + 1, `exactly one ${type} install is started`);
				assert.ok(tab.installs.at(-1).includes(name), `the install is for ${name}: ${tab.installs.at(-1)}`);
			});
		}
		await check('a Docker Hub result can be installed', async () => {
			const before = tab.installs.length, at = tab.posts.length;
			tab.ctx.dockerConvert(button[1], button[2]);
			await tab.settle(at);
			assert.equal(tab.installs.length, before + 1, 'exactly one install is started');
			assert.match(tab.installs.at(-1), /AddContainer.*dockerConvert_/, 'the install opens AddContainer with the converted template');
		});
		await secondTab;
		for (const error of [...tab.errors, ...early.errors]) throw error;
	} finally { await sandbox.destroy(); }
}

/* A second tab refreshing the small feed must not lose the download already running. */
async function refreshTest() {
	const sandbox = createSandbox();
	try {
		const tab = await bootstrap(sandbox, 'refreshtab');
		const hydrate = tab.posts.find(post => post.action === 'hydrateFullFeed');
		await sandbox.until(sandbox.fullFeedRequested, 'the full feed download to start');
		console.log('\nAnother tab refreshes the feed during the download');
		const refresh = sandbox.request({action: 'force_update', forceFeedRefresh: 'true', tabId: 'othertab01'});
		const other = sandbox.request({action: 'hydrateFullFeed', tabId: 'othertab01'});
		await check('the refresh finishes without waiting for the download', async () => assert.equal((await refresh).status, 'ok', 'the refresh reports success'));
		assert.equal(hydrate.response.settled, false, 'The download ended early, so the overlap was not tested');
		const release = await sandbox.holdFeedLock();
		sandbox.openGate();
		await check('the full feed is not saved while a refresh holds the feed lock', async () => {
			/* A save that ignored the lock would land well within this time. */
			await new Promise(resolve => setTimeout(resolve, 1000));
			assert.equal(sandbox.fullFeedReady(), false, 'the full feed is not on disk yet');
			assert.equal(hydrate.response.settled, false, 'the download is still waiting for the lock');
		});
		release();
		await check('the running download still completes', async () => {
			assert.equal((await hydrate.response).status, 'ok', 'the download reports success once the lock is free');
			assert.ok(sandbox.fullFeedReady(), 'the full feed is on disk after the lock is released');
		});
		await check('the other tab uses it instead of downloading again', async () => assert.equal((await other).status, 'already_fresh', 'the other tab is told the feed is already there'));
		for (const error of tab.errors) throw error;
	} finally { await sandbox.destroy(); }
}

async function failureTest() {
	const sandbox = createSandbox();
	try {
		sandbox.breakFullFeed();
		sandbox.openGate();
		const tab = await bootstrap(sandbox, 'failedtab1');
		tab.sidebar = `<div class='${PENDING}'></div>`;
		await tab.posts.find(post => post.action === 'hydrateFullFeed').handled;
		const cards = cardsOf(await tab.request({action: 'get_content', filter: 'SampleDocker', maxPerPage: 12}));
		const appPath = pathOf(cards, 'SampleDocker');
		const popup = await tab.request({action: 'getPopupDescription', appName: 'SampleDocker', appPath});
		const from = tab.posts.length;
		tab.ctx.popupInstallXML(appPath, 'default');
		await tab.posts[from].handled;
		const install = await tab.posts[from].response;
		console.log('\nInstalls stay blocked if the full feed download fails');
		await check('browsing still works', () => assert.match(cards, /SampleDocker/, 'the app is still found by searching'));
		await check('the sidebar explains the failure', () => assert.match(tab.notice || '', /could not be downloaded/, 'the notice says the details could not be downloaded'));
		await check('the sidebar still offers no install', () => assert.doesNotMatch(stickyActions(popup.description), /actionsPopup|onclick/, 'the sidebar has no install or action button'));
		await check('an Install request is refused', () => {
			assert.ok(install.error, 'the request is answered with an error');
			assert.deepEqual(tab.installs, [], 'no install is started after the failed download');
			assert.equal(sandbox.has(path.relative(sandbox.root, appPath)), false, 'no template file is written after the failed download');
		});
		await check('Previous Apps and Docker Hub installs are refused', async () => {
			const at = tab.posts.length;
			tab.selected = {docker: ['PreviousDocker'], plugin: ['https://example.com/previous.plg']};
			tab.ctx.installMulti();
			tab.ctx.dockerConvert('hubuser/hubapp', '');
			await tab.settle(at);
			assert.deepEqual(tab.installs, [], 'neither the bulk install nor the Docker Hub install starts');
			assert.equal(tab.alerts.filter(title => title === 'Unavailable until feed downloads').length, 2, 'both attempts tell the user why nothing happened');
			assert.match(tab.alertText, /could not be downloaded/, 'the message says the details could not be downloaded');
		});
		await Promise.all(tab.posts.map(post => post.handled));
		sandbox.repairFullFeed();
		await check('trying again after the feed recovers brings back the Install button', async () => {
			Object.assign(tab.ctx.data, {sidebarappname: 'SampleDocker', sidebarapppath: appPath});
			tab.sidebar = popup.description;
			const at = tab.posts.length;
			tab.ctx.dockerConvert('hubuser/hubapp', '');
			for (let i = at; i < tab.posts.length; i++) await tab.posts[i].handled;
			assert.ok(sandbox.fullFeedReady(), 'the full feed is on disk after the retry');
			assert.match(tab.sidebar, /actionsInstall/, 'the Install button is back');
			assert.equal(tab.ctx.caFeedFailed, false, 'the failure is forgotten');
		});
		for (const error of tab.errors) throw error;
	} finally { await sandbox.destroy(); }
}

(async () => {
	await windowTest();
	await refreshTest();
	await failureTest();
	console.log(`\nPassed: ${passed}    Failed: ${failures.length}`);
	process.exitCode = failures.length ? 1 : 0;
})().catch(error => { console.error(error); process.exitCode = 1; });
