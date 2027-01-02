/* Favourites on the page: the Favourite badge follows every change at once, a repository card has a checkbox, and one
   button saves everything that was ticked and unticked. Most repository names have an apostrophe, as in "binhex's Repository". */
const { assert, test } = require('./chatty.cjs');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const plugin = path.join(__dirname, '../source/community.applications/usr/local/emhttp/plugins/community.applications');
/* The text of a translation is the text itself. */
const page = fs.readFileSync(path.join(plugin, 'Apps.page'), 'utf8').replace(/<\?=?tr\((["'])(.*?)\1\);?\?>/g, '$2');
const helpers = fs.readFileSync(path.join(plugin, 'javascript/helpers.js'), 'utf8');
const clicks = fs.readFileSync(path.join(plugin, 'javascript/clickHandlers.js'), 'utf8');
const read = (source, name) => source.match(new RegExp(`^function ${name}\\([^]*?^}`, 'm'))[0];
const tickHandler = clicks.match(/"click", "\.ca_favouriteCheck", (function\(\) \{[^]*?\n\t\})\);/)[1];
const saveHandler = clicks.match(/"click", "\.caChangeFavourites", (function\(\) \{[^]*?\n\t\})\);/)[1];
const reload = page.match(/window\.caReloadInPlace = (function\(\) \{[^]*?\n\t\});/)[1];

const NAMES = ["binhex's Repository", 'linuxserver.io', "Bob's and Al's Repository", '123', 'constructor'];

/* A page with a badge and a checkbox for each repository. The server keeps the favourites. */
function open(favourites, names = NAMES) {
	const server = { favourites: favourites.slice(), posts: [], saves: true, held: null, reloads: 0 };
	const card = name => ({ name, shown: server.favourites.includes(name), checked: server.favourites.includes(name) });
	let cards = names.map(card);
	const button = { label: '', hidden: true };
	const bar = { hidden: true };
	const menu = { enabled: null };
	const sidebar = []; // Favourite buttons
	const nothing = { toggleClass() { return nothing; }, hide() { return nothing; }, html() { return nothing; } };
	const wrap = item => ({
		attr: name => { assert.equal(name, 'data-repository', 'the repository is read as text'); return item.name; },
		toggle(show) { assert.equal(typeof show, 'boolean', 'the badge is told to show or hide'); item.shown = show; },
		prop(name, value) { item[name] = value; },
		hasClass: name => item.classes.has(name),
		toggleClass(names, on) { names.split(' ').forEach(name => (on === undefined ? item.classes.has(name) : !on) ? item.classes.delete(name) : item.classes.add(name)); return this; },
	});
	const query = selector => {
		if (typeof selector !== 'string') return wrap(selector);
		if (selector === '.favouriteCardBackground' || selector === '.ca_favouriteCheck') return { each(callback) { cards.forEach(item => callback.call(item)); } };
		if (selector === '.caChangeFavourites') return { html(text) { button.label = text; return this; }, toggleClass(name, on) { button.hidden = on; return this; } };
		if (selector === '.caAllResultsBar') return { toggleClass(name, on) { bar.hidden = on; } };
		if (selector === '.ca_favouriteRepo') return { each(callback) { sidebar.forEach(item => callback.call(item)); } };
		if (selector === '.favouriteRepo') return { toggleClass(name, on) { if (name === 'caMenuEnabled') menu.enabled = on; return this; } };
		return nothing;
	};
	query.each = (object, callback) => Object.keys(object).forEach(key => callback.call(object[key], key, object[key]));
	query.trim = text => String(text).trim();
	const context = vm.createContext({
		$: query,
		data: { favourites: null, favouriteChanges: {}, searchAllResults: false },
		sprintf: (text, ...values) => values.reduce((done, value) => done.replace('%s', value), text),
		caReloadInPlace() { server.reloads++; },
		clearMultiInstall() {}, caNextListRequest() {},
		post(request, done) {
			server.posts.push(JSON.parse(JSON.stringify(request)));
			const answer = () => {
				if (server.saves) server.favourites = server.favourites.filter(name => !(request.remove || []).includes(name)).concat(request.add || []);
				done({ saved: server.saves, favourites: server.favourites.slice() });
			};
			if (server.hold) server.held = answer; else answer();
		},
	});
	vm.runInContext([...['caFavouriteChanges', 'caSyncFavourites', 'caSetFavourites', 'caPostFavourites', 'hideMultiInstall'].map(name => read(helpers, name)),
		...['setFavourite', 'caUpdateAllResults'].map(name => read(page, name)), `var tick = ${tickHandler}; var save = ${saveHandler};`].join('\n'), context);
	context.caSetFavourites(server.favourites.slice());
	const shown = key => cards.filter(item => item[key]).map(item => item.name);
	return {
		server, context, menu, sidebar,
		badges: () => shown('shown'), ticks: () => shown('checked'),
		button: () => button.hidden ? '' : button.label, bar: () => !bar.hidden,
		tick(name) { const item = cards.find(item => item.name === name); item.checked = !item.checked; context.tick.call(item); },
		save: () => context.save(),
		/* The Favourite button of the sidebar. */
		press(name) { const control = { name, classes: new Set([server.favourites.includes(name) ? 'fav' : 'nonfav']) }; context.setFavourite(control); return [...control.classes].join(); },
		/* Cards that scroll back in are as the server drew them at first. */
		redraw(list) { cards = (list || names).map(name => ({ name, shown: favourites.includes(name), checked: favourites.includes(name) })); context.caSyncFavourites(); },
	};
}

test('the Favourite button adds a repository and keeps the others', () => {
	for (const name of NAMES.slice(1)) {
		const opened = open([NAMES[0]]);
		assert.equal(opened.press(name), 'fav', `the button of ${name} is on`);
		assert.deepEqual(opened.badges().sort(), [NAMES[0], name].sort(), `both repositories show the badge: ${name}`);
		assert.deepEqual(opened.server.posts, [{ action: 'changeFavourites', add: [name] }], 'only that repository is sent');
	}
});
test('the Favourite button removes only its own repository', () => {
	const opened = open([NAMES[0], NAMES[1]]);
	assert.equal(opened.press(NAMES[0]), 'nonfav', 'the button is off');
	assert.deepEqual(opened.badges(), [NAMES[1]], 'the other favourite keeps its badge');
	assert.equal(opened.menu.enabled, true, 'Favourite Repo can be opened');
	opened.press(NAMES[1]);
	assert.deepEqual([opened.badges(), opened.menu.enabled], [[], false], 'without favourites it can not');
});
test('the Favourite button goes back when the server could not save', () => {
	const opened = open([NAMES[0]]);
	opened.server.saves = false;
	assert.equal(opened.press(NAMES[1]), 'nonfav', 'the button is off again');
	assert.deepEqual(opened.badges(), [NAMES[0]], 'the badges did not change');
});
test('an app without a repository never shows the badge', () => {
	assert.deepEqual(open([NAMES[0]], ['', NAMES[0]]).badges(), [NAMES[0]]);
});
test('favourites are ticked, and there is no button before something changes', () => {
	const opened = open([NAMES[0], NAMES[2]]);
	assert.deepEqual([opened.ticks(), opened.button(), opened.bar()], [[NAMES[0], NAMES[2]], '', false]);
});
test('the one button counts what will be removed and added', () => {
	const opened = open([NAMES[0], NAMES[1]]);
	opened.tick(NAMES[2]);
	assert.equal(opened.button(), 'Add 1 to favourites');
	opened.tick(NAMES[3]);
	assert.equal(opened.button(), 'Add 2 to favourites');
	opened.tick(NAMES[0]);
	assert.equal(opened.button(), 'Add 2, Remove 1 from favourites');
	opened.tick(NAMES[1]);
	assert.equal(opened.button(), 'Add 2, Remove 2 from favourites');
	assert.equal(opened.bar(), true, 'the bar at the bottom is on screen');
	for (const name of NAMES.slice(0, 4)) opened.tick(name);
	assert.deepEqual([opened.button(), opened.bar()], ['', false], 'ticking everything back leaves nothing to save');
	assert.deepEqual(opened.server.posts, [], 'nothing was sent yet');
});
test('the button saves only the changes, so favourites that are not on the page stay', () => {
	const opened = open(['Not on the page', NAMES[0]]);
	opened.tick(NAMES[0]);
	opened.tick(NAMES[2]);
	opened.tick(NAMES[4]);
	opened.save();
	assert.deepEqual(opened.server.posts, [{ action: 'changeFavourites', add: [NAMES[2], NAMES[4]], remove: [NAMES[0]], sort: true }]);
	assert.equal(opened.server.reloads, 1, 'the list is loaded again in its new order');
	assert.deepEqual(opened.server.favourites, ['Not on the page', NAMES[2], NAMES[4]]);
	assert.deepEqual([opened.badges(), opened.ticks(), opened.button()], [[NAMES[2], NAMES[4]], [NAMES[2], NAMES[4]], ''], 'the cards show it and the button is gone');
});
test('a change that could not be saved stays ticked', () => {
	const opened = open([NAMES[0]]);
	opened.server.saves = false;
	opened.tick(NAMES[1]);
	opened.save();
	assert.deepEqual([opened.ticks(), opened.button()], [[NAMES[0], NAMES[1]], 'Add 1 to favourites']);
	assert.equal(opened.server.reloads, 0, 'the order is the same, so the list stays');
});
test('a box that is clicked while the button saves keeps its tick', () => {
	const opened = open([]);
	opened.server.hold = true;
	opened.tick(NAMES[0]);
	opened.save();
	opened.tick(NAMES[1]);
	opened.server.held();
	assert.deepEqual([opened.badges(), opened.ticks(), opened.button()], [[NAMES[0]], [NAMES[0], NAMES[1]], 'Add 1 to favourites']);
});
test('cards that scroll back into view show the ticks and badges of now', () => {
	const opened = open([NAMES[0]]);
	opened.press(NAMES[1]);
	opened.tick(NAMES[0]);
	opened.tick(NAMES[2]);
	opened.redraw([]);
	assert.equal(opened.button(), 'Add 1, Remove 1 from favourites', 'changes on cards out of view still count');
	opened.redraw();
	assert.deepEqual([opened.ticks(), opened.badges()], [[NAMES[1], NAMES[2]], [NAMES[0], NAMES[1]]]);
});
test('the Favourite button of the sidebar settles a tick on the card', () => {
	const opened = open([]);
	opened.tick(NAMES[0]);
	opened.press(NAMES[0]);
	assert.deepEqual([opened.ticks(), opened.button()], [[NAMES[0]], ''], 'it is a favourite, with nothing left to save');
	opened.press(NAMES[0]);
	assert.deepEqual([opened.ticks(), opened.button()], [[], ''], 'and the old tick does not come back when it is removed');
});
test('leaving the list forgets the ticks that were not saved', () => {
	const opened = open([NAMES[0]]);
	opened.tick(NAMES[1]);
	opened.context.hideMultiInstall();
	assert.deepEqual([opened.ticks(), opened.button(), opened.server.posts], [[NAMES[0]], '', []]);
});
test('a saved tick does not come back when the favourite is removed somewhere else', () => {
	const opened = open([]);
	opened.tick(NAMES[0]);
	opened.save();
	opened.context.caSetFavourites([]);
	assert.deepEqual([opened.ticks(), opened.button()], [[], '']);
});
test('nothing is loaded again when another list was opened while the button saves', () => {
	const opened = open([]);
	opened.server.hold = true;
	opened.tick(NAMES[0]);
	opened.save();
	opened.context.data.listRequest = 7;
	opened.server.held();
	assert.equal(opened.server.reloads, 0);
});

/* The reload after the button: top is the number of the first card on screen. */
function reloadAt(top, during = () => {}) {
	const main = { scrollTop: 5000 };
	const events = [];
	const context = vm.createContext({
		$: () => [main], caCardCache: { generation: 3 }, data: { maxPerPage: 12, selected: 'x', searchEpoch: 1, listRequest: 2 },
		caCurrentTopGlobalIndex: () => top,
		updateDisplay(content, append) { events.push(`show ${content} ${append}`); main.scrollTop = 0; },
		caJumpFill() { events.push(`fill at ${main.scrollTop}`); },
		post(request, done) {
			events.push(`${request.action} ${request.pageNumber} of ${request.maxPerPage}`);
			during(context, main);
			done({ display_data: 'cards' });
		},
	});
	vm.runInContext(`(${reload})()`, context);
	assert.ok(context.caCardCache.generation > 3, 'pages in the old order that are still loading are dropped');
	return events;
}
test('the reload keeps the scroll position', () => {
	assert.deepEqual(reloadAt(0), ['display_content 1 of 12', 'show cards false', 'fill at 5000']);
	assert.deepEqual(reloadAt(40), ['display_content 4 of 12', 'show cards false', 'fill at 5000']);
	assert.deepEqual(reloadAt(40, (context, main) => { main.scrollTop = 5200; }).pop(), 'fill at 5200', 'also when it was scrolled while loading');
});
test('the reload is dropped when something else was opened', () => {
	for (const key of ['listRequest', 'searchEpoch'])
		assert.deepEqual(reloadAt(0, context => { context.data[key]++; }), ['display_content 1 of 12'], key);
	assert.deepEqual(reloadAt(0, context => { context.caCardCache.generation++; }), ['display_content 1 of 12'], 'generation');
});
test('a sidebar that was opened during a save gets the right button', () => {
	const opened = open([NAMES[0]]);
	opened.sidebar.push({ name: NAMES[0], classes: new Set(['fav']) }, { name: NAMES[2], classes: new Set(['nonfav']) });
	opened.tick(NAMES[0]);
	opened.tick(NAMES[2]);
	opened.save();
	assert.deepEqual(opened.sidebar.map(item => [...item.classes].join()), ['nonfav', 'fav']);
});
