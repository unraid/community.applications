// Run with: node tests/test_beta_feed_order.cjs [Apps.page]
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const page = fs.readFileSync(process.argv[2] || path.join(__dirname, '../source/community.applications/usr/local/emhttp/plugins/community.applications/Apps.page'), 'utf8');
const refreshes = [];
const checks = [];
let render;
let visible = false;
const menu = {removeClass() {}, addClass() {}, hide() {visible = false;}};
const $ = () => ({...menu, toggle(value) {visible = value;}});
$.cookie = () => false;
const noop = () => {};
const context = vm.createContext({
  $, ca_betaChecked: false, ca_betaFeedReady: false, ca_betaFeedGeneration: 0,
  clearSearchBox: noop, clearCategory: noop, disableSearch: noop,
  getCategories: noop, data: {}, startupSearch: '',
  post(options, callback) {
    assert.equal(options.action, 'force_update');
    refreshes.push(callback);
  },
  postNoSpin(options, callback) {
    assert.equal(options.action, 'checkCABeta');
    checks.push(callback);
  },
  getContent() {render = () => context.checkCABeta();},
  updateDisplay() {context.checkCABeta();},
});
for (const name of ['updateContent', 'checkCABeta']) {
  const source = page.match(new RegExp('^function ' + name + '\\([^]*?^}', 'm'));
  assert.ok(source, name + ' exists');
  vm.runInContext(source[0].replace(/<\?[^]*?\?>/g, ''), context);
}
context.checkCABeta();
assert.equal(checks.length, 0, 'Do not read the old feed before force_update starts');
context.updateContent();
context.checkCABeta();
assert.equal(checks.length, 0, 'Do not read the feed while force_update is pending');
refreshes.shift()({status: 'ok'});
assert.equal(checks.length, 0, 'Wait for display after refreshing the feed');
render();
assert.equal(checks.length, 1);
const oldResponse = checks.shift();
context.updateContent();
oldResponse({available: true});
assert.equal(visible, false, 'Ignore an availability response from before the new refresh');
refreshes.shift()({status: 'ok'});
render();
checks.shift()({available: false});
assert.equal(visible, false, 'A removed feed entry stays hidden');
oldResponse({available: true});
assert.equal(visible, false, 'Ignore old responses after the new refresh completes too');
render();
assert.equal(checks.length, 0, 'Check only once for each refreshed feed');
context.updateContent();
refreshes.shift()({data: 'Download failed'});
assert.equal(checks.length, 0, 'Do not check the feed after a failed refresh');
context.ca_betaFeedReady = true;
context.checkCABeta();
checks.shift()({available: true});
assert.equal(visible, true, 'Restoring an existing feed can show the menu');
console.log('PASS: feed refresh ordering, display timing, stale replies, removed entry, failure, and restored feed');
