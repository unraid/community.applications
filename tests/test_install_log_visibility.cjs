// Run with: node tests/test_install_log_visibility.cjs
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const root = path.join(__dirname, '../source/community.applications/usr/local/emhttp/plugins/community.applications');
const page = fs.readFileSync(path.join(root, 'Apps.page'), 'utf8');
const start = page.indexOf('\t\tif ( caCanRestore ) {');
const end = page.indexOf('\t\t} else {\n\t\t\tpost({action:"defaultSortOrder"}', start);
assert(start >= 0 && end > start);
const restore = (page.slice(start, end) + '\n}').replace(/<\?[\s\S]*?\?>/g, '');
const helper = page.match(/^function caRefreshInstallLogStatus\([^]*?^}/m)?.[0] || '';
for (const exists of [false, true]) {
  let hidden = false;
  const requests = [];
  vm.runInNewContext(helper + '\n' + restore, {
    caCanRestore: true, caSavedState: {scrollY: 0}, data: {currentpage: 1, maxPerPage: 12},
    getCategories() {}, restoreState() {}, dockerSearch() {}, refreshDisplay() {},
    searchBoxAwesomplete: {close() {}}, downloadStatistics() {},
    postNoSpin(options, callback) { requests.push(options.action); callback({exists}); },
    $(selector) { assert.equal(selector, '.caInstallLogs,.caCreditsInstallLogs'); return {toggleClass(name, value) {assert.equal(name, 'ca_hide'); hidden = value;}}; },
  });
  assert.deepEqual(requests, ['getInstallLogStatus'], 'Restored pages must check log availability without updateContent');
  assert.equal(hidden, !exists, 'Restored page shows only an existing log');
}
console.log('PASS: restored pages refresh install-log visibility for existing and missing logs');
