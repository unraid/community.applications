const { assert } = require('./chatty.cjs');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname,
	'../source/community.applications/usr/local/emhttp/plugins/community.applications/Apps.page'), 'utf8');
const changePage = source.match(/function changePage\(pageNumber, append\) \{[\s\S]*?\n\}\n\n\/\*\*/);
assert.ok(changePage, 'page fetch handler exists');

const data = { searchEpoch: 1, nextpage: 5, selected: false, maxPerPage: 12 };
const cache = { generation: 0 };
let callback;
let applied = 0;
const context = {
	data,
	caCardCache: cache,
	searchBoxAwesomplete: null,
	caRestoreCommittedSearchIfDrafted() {},
	post(_request, done) { callback = done; },
	postNoSpin(_request, done) { callback = done; },
	updateDisplay() { applied++; },
	scrollToTop() {},
};
vm.runInNewContext(changePage[0].replace(/\n\n\/\*\*$/, ''), context);

context.changePage(5, true);
data.searchEpoch++;
data.nextpage = 0; // the newer empty search has cleared pagination
callback({ display_data: { cards: ['old result'], totalApps: 48 } });
assert.equal(applied, 0, 'a page from the prior search cannot replace empty results');
assert.equal(data.nextpage, 0, 'the late answer does not bring back a next page');

context.changePage(1, true);
callback({ display_data: { cards: ['current result'], totalApps: 1 } });
assert.equal(applied, 1, 'the current search can still load another page');

const jump = source.match(/var caJumpToPage = function\(el\) \{[\s\S]*?\n\t\};/);
const rebase = source.match(/var caRebaseForViewport = function\(\) \{[\s\S]*?\n\t\};/);
assert.ok(jump && rebase, 'scrollbar jump and resize handlers exist');

const lateApplies = [];
for (const newer of ['search', 'order']) for (const [name, handler] of [['scrollbar jump', jump], ['viewport resize', rebase]]) {
	let lateCallback;
	let lateApplied = 0;
	const state = { searchEpoch: 1, totalApps: 48, maxPerPage: 12, nextpage: 5 };
	const cards = [
		{ getBoundingClientRect: () => ({ top: 2000, bottom: 2100 }) },
		{ getBoundingClientRect: () => ({ top: 2100, bottom: 2200 }) },
	];
	const env = {
		data: state, window: { caScrollbarHeld: false },
		caCardCache: { offset: 0 },
		$: () => ({ length: 1, find: () => cards }),
		caVirtScrollRow: () => ({ topRow: 50, perRow: 4 }),
		caJumpFill() {},
		caCurrentTopGlobalIndex: () => 0,
		getMaxPerPage: () => 24,
		post(_request, done) { lateCallback = done; },
		postNoSpin(_request, done) { lateCallback = done; },
		updateDisplay() { lateApplied++; },
	};
	vm.runInNewContext(handler[0] + '\nthis.startRequest = ' + (name === 'scrollbar jump' ? 'caJumpToPage' : 'caRebaseForViewport') + ';', env);
	env.startRequest({ scrollTop: 1000, clientHeight: 100, getBoundingClientRect: () => ({ top: 0 }) });
	assert.equal(typeof lateCallback, 'function', `${name} started a page request`);
	if (newer === 'search') state.searchEpoch++;
	else env.caCardCache.generation = 1; // the favourites were sorted to the top
	state.nextpage = 0;
	lateCallback({ display_data: { cards: ['old result'], totalApps: 48 } });
	lateApplies.push(lateApplied);
}
assert.deepEqual(lateApplies, [0, 0, 0, 0], 'jump and resize responses cannot repaint a newer search, or a list in a new order');
const moveToEnd = source.match(/postFnEnd\(\{[^]*?\n\t\t\tif \((.*)\) return;/);
assert.match(moveToEnd[1], /generation \|\| 0\) !== reqGen .*searchEpoch \|\| 0\) !== reqEpoch/, 'nor can the response of the jump to the end');

console.log('PASS: stale page responses do not replace a newer search');
