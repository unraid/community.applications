/* Every open tab must have its own ID, because the server keeps the list on screen, the sort order
   and the feed marker of each tab in files named after it. Browsers copy sessionStorage into a
   duplicated tab, but not the window name. */
const { assert, test } = require('./chatty.cjs');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const plugin = path.join(__dirname, '../source/community.applications/usr/local/emhttp/plugins/community.applications');
const apps = fs.readFileSync(path.join(plugin, 'Apps.page'), 'utf8');
const helpers = fs.readFileSync(path.join(plugin, 'javascript/helpers.js'), 'utf8');

const start = apps.indexOf('(function() {', apps.indexOf('/* Per-tab id:'));
const startup = apps.slice(start, apps.indexOf('\n})();\n', start) + 7);
const session = helpers.slice(helpers.indexOf('function caSessGet('), helpers.indexOf('/**', helpers.indexOf('function caSessRemove(')));
const post = helpers.slice(helpers.indexOf('\nfunction post('), helpers.indexOf('\n}\n', helpers.indexOf('\nfunction post(')) + 3);

const storage = (items, blocked) => {
	const refuse = () => { if (blocked) throw new Error('storage is blocked'); };
	return {
		getItem(key) { refuse(); return key in items ? items[key] : null; },
		setItem(key, value) { refuse(); items[key] = String(value); },
		removeItem(key) { refuse(); delete items[key]; },
	};
};

const newTab = (name = '') => ({ name, items: {} });
/* What Chrome and Firefox do for Duplicate, and for window.open with a name. */
const copyOf = (tab, name = '') => ({ name, items: { ...tab.items } });

/* Load the Apps page in a tab. Returns the ID that the first request sends. */
function load(tab, { http = false, blocked = false } = {}) {
	const sent = [];
	const context = {
		data: {}, swal: { setDefaults() {} }, document: { cookie: '', querySelector: () => null },
		sessionStorage: storage(tab.items, blocked), localStorage: storage({}),
		crypto: http ? {} : { randomUUID: () => globalThis.crypto.randomUUID() },
		execURL: '/exec.php', postCount: 0, caDebug() {}, mySpinner() {},
	};
	context.window = context;
	context.name = tab.name;
	const answer = { done: () => answer, fail: () => answer };
	context.$ = { post: (_url, options) => { sent.push(options); return answer; }, each: (list, run) => list.forEach((value, i) => run(i, value)) };
	vm.createContext(context);
	vm.runInContext(session + post + startup, context);
	vm.runInContext("post({action: 'registerTab', noSpinner: true})", context);
	tab.name = context.name;
	assert.match(sent[0].tabId, /^[A-Za-z0-9_-]{8,64}$/, 'the first request has an ID that the server accepts');
	return sent[0].tabId;
}

for (const http of [false, true]) {
	const how = http ? 'over plain http, without crypto.randomUUID' : 'over https';

	test(`a tab keeps its ID ${how}`, () => {
		const tab = newTab();
		const id = load(tab, { http });
		assert.equal(load(tab, { http }), id, 'a reload, or going away and back, keeps the ID');
		assert.notEqual(load(newTab(), { http }), id, 'a new tab gets another ID');
	});

	test(`a duplicated tab gets its own ID ${how}`, () => {
		const tab = newTab();
		const id = load(tab, { http });
		const copy = copyOf(tab);
		const copyId = load(copy, { http });
		assert.notEqual(copyId, id, 'the copy does not use the ID of the first tab');
		assert.equal(load(copy, { http }), copyId, 'the copy keeps its own ID in a reload');
		assert.equal(load(tab, { http }), id, 'the first tab keeps its ID');
		assert.equal(new Set([id, copyId, load(copyOf(copy), { http }), load(copyOf(copy), { http })]).size, 4, 'copies of the copy get their own IDs too');
	});
}

test('a tab duplicated on another page gets its own ID when it opens Apps', () => {
	const tab = newTab();
	const id = load(tab);
	const copy = copyOf(tab);
	assert.equal(load(tab), id, 'the first tab comes back with its ID');
	assert.notEqual(load(copy), id, 'the copy gets another ID, also when it comes back last');
});

test('a tab that was opened with a window name keeps that name', () => {
	const tab = newTab('unraid');
	const id = load(tab);
	assert.equal(tab.name, 'unraid', 'links that open in this named window still find it');
	assert.equal(load(tab), id, 'a reload keeps the ID');
	assert.notEqual(load(copyOf(tab)), id, 'a copy without the name gets another ID');
	assert.notEqual(load(copyOf(tab, 'other')), id, 'a copy with another name gets another ID');
});

test('a copy does not restore the view of the first tab', () => {
	const tab = newTab();
	load(tab);
	const view = { ca_state: '{"v":1}', sidebarAppPath: '/tmp/app.xml', sidebarAppName: 'App' };
	Object.assign(tab.items, view, { ca_forceFeedReload: 'true' });
	const copy = copyOf(tab);
	load(copy);
	for (const key in view) assert.ok(!(key in copy.items), `the copy drops ${key}, because the list it belongs to is stored under the other ID`);
	assert.equal(copy.items.ca_forceFeedReload, 'true', 'the copy still downloads a feed that did not match');
	load(tab);
	for (const key in view) assert.equal(tab.items[key], view[key], `the first tab keeps ${key} in a reload`);
});

test('a tab that lost its window name starts like a new tab', () => {
	/* A suspended tab, or Firefox after a visit to another site. This cannot be told reliably from a copy without
	   code on every Unraid page, and a new ID is always safe. */
	const tab = newTab();
	const id = load(tab);
	tab.items.ca_state = '{"v":1}';
	tab.name = '';
	const newId = load(tab);
	assert.notEqual(newId, id, 'it gets a new ID');
	assert.ok(!('ca_state' in tab.items), 'it does not restore a view that is stored under the old ID');
	assert.equal(load(tab), newId, 'it keeps the new ID from then on');
});

test('a tab has an ID when the browser blocks sessionStorage', () => {
	assert.notEqual(load(newTab(), { blocked: true }), load(newTab(), { blocked: true }), 'each load has its own ID');
});
