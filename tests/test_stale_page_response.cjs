const assert = require('node:assert/strict');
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
assert.equal(data.nextpage, 0);

context.changePage(1, true);
callback({ display_data: { cards: ['current result'], totalApps: 1 } });
assert.equal(applied, 1, 'the current search can still load another page');

console.log('PASS: stale page responses do not replace a newer search');
