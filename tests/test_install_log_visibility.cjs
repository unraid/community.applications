// Run with: node tests/test_install_log_visibility.cjs
const { assert } = require('./chatty.cjs');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const root = path.join(__dirname, '../source/community.applications/usr/local/emhttp/plugins/community.applications');
const page = fs.readFileSync(path.join(root, 'Apps.page'), 'utf8');
const start = page.indexOf('\t\tif ( caCanRestore ) {');
const end = page.indexOf('\t\t} else {\n\t\t\tpost({action:"defaultSortOrder"}', start);
assert(start >= 0 && end > start, 'the restore code is found in Apps.page');
const restore = (page.slice(start, end) + '\n}').replace(/<\?[\s\S]*?\?>/g, '');
const helper = page.match(/^function caRefreshInstallLogStatus\([^]*?^}/m)?.[0] || '';
for (const exists of [false, true]) {
  let hidden = false;
  const requests = [];
  vm.runInNewContext(helper + '\n' + restore, {
    caHasInstallLogs: true, caCanRestore: true, caSavedState: {scrollY: 0}, data: {currentpage: 1, maxPerPage: 12},
    getCategories() {}, restoreState() {}, dockerSearch() {}, refreshDisplay() {},
    searchBoxAwesomplete: {close() {}}, downloadStatistics() {},
    postNoSpin(options, callback) { requests.push(options.action); callback({exists}); },
    $(selector) { assert.equal(selector, '.caInstallLogs,.caCreditsInstallLogs', 'both Install Logs buttons are switched together'); return {toggleClass(name, value) {assert.equal(name, 'ca_hide', 'the buttons are switched with the ca_hide class'); hidden = value;}}; },
  });
  assert.deepEqual(requests, ['getInstallLogStatus'], 'Restored pages must check log availability without updateContent');
  assert.equal(hidden, !exists, 'Restored page shows only an existing log');
}
// Before Unraid 7.4: no request, no dialog, and no buttons in the page.
const show = page.match(/^function caShowInstallLogs\([^]*?^}/m)[0];
vm.runInNewContext(helper + '\n' + show + '\ncaRefreshInstallLogStatus(); caShowInstallLogs();', {
  caHasInstallLogs: false,
  postNoSpin() { assert.fail('no log request before 7.4'); },
  openChanges() { assert.fail('no log dialog before 7.4'); },
});
const skin = fs.readFileSync(path.join(root, 'skins/Narrow/skin.html'), 'utf8');
const gated = /<\? if \(\$hasInstallLogs\):[^\n]*\n[^]*?<\? endif; \?>/g;
assert.equal((skin.match(gated) || []).length, 3, 'every Install Logs button is behind the version check');
assert.doesNotMatch(skin.replace(gated, ''), /class='[^']*InstallLogs/, 'no button is left outside the version check');
const gate = page.match(/^\$hasInstallLogs = version_compare\(.*,"([^"]+)",">"\);$/m);
assert.equal(gate && gate[1], '7.3.9999', '7.4 betas have Install Logs, 7.3 does not');
console.log('PASS: before 7.4 there are no Install Logs');
// A click on a row asks for that log, unless it ended a text selection.
const clicks = fs.readFileSync(path.join(root, 'javascript/installLogs.js'), 'utf8');
const rowCode = clicks.slice(clicks.indexOf('\t$("body").on("click", ".caInstallLogRow"'), clicks.indexOf('\t// Done goes back to the list'));
let selected = '', clickRow;
const asked = [];
vm.runInNewContext(rowCode, {
  String, window: {getSelection: () => selected},
  $: Object.assign(() => ({on(event, selector, handler) {clickRow = handler;}, closest: () => ({data() {}}), data: () => 123}), {
    post(url, data) {asked.push([url.split('/').pop(), data.taskId]); return {always() {}};},
  }),
});
clickRow();
selected = 'docker run';
clickRow();
assert.deepEqual(asked, [['get_install_log.php', '123']], 'only the click without a text selection asks for its log');
console.log('PASS: a click on a row opens its log');
// What the log shows for each answer.
for (const [args, expected] of [
  [[{html: '<b>log</b>'}, 'success'], '<b>log</b>'],
  [[{html: ''}, 'success'], 'text of empty'],
  [[{html: null}, 'success'], 'text of failed'],
  [[{status: 500}, 'error'], 'text of failed'],
]) {
  let answered, shown;
  const stored = {};
  const part = new Proxy({}, {get: (target, name) => ({
    html: value => {shown = value; return part;}, text: value => {shown = value; return part;},
    data: (key, value) => {
      if (value !== undefined) {stored[key] = value; return part;}
      return key === 'task' ? 'a1' : key in stored ? stored[key] : 'text of ' + key;
    },
  })[name] || (() => part)});
  vm.runInNewContext(rowCode, {
    String, window: {getSelection: () => ''},
    $: Object.assign(target => typeof target === 'string' && target[0] === '<' ? part : ({on(event, selector, handler) {clickRow = handler;}, closest: () => part, data: () => 'a1', hasClass: () => false, children: () => part}), {
      post: () => ({always(handler) {answered = handler;}}),
    }),
  });
  clickRow();
  const first = answered;
  clickRow();
  first({html: 'late'}, 'success');
  assert.equal(shown, undefined, 'the answer to an earlier click is ignored');
  answered(...args);
  assert.equal(shown, expected, `the row shows "${expected}"`);
  delete stored.caInstallLogsOpening;
  answered({html: 'late'}, 'success');
  assert.equal(shown, expected, 'and so is one after going back to the list');
}
console.log('PASS: a log that could not be loaded says so');
// Done goes back to the list while a log is open. Otherwise the dialog gets the click and closes.
const backStart = clicks.indexOf('\t// Done goes back to the list');
const backCode = clicks.slice(backStart, clicks.indexOf('\t}, true);', backStart) + 10);
let clickDone, viewOpen = true, stopped = 0, scrolled;
const forgotten = [];
const dialog = {data: () => 200, removeData: key => forgotten.push(key), find: () => ({removeClass() {}}), parent: () => ({scrollTop(top) {scrolled = top;}})};
const view = {
  get length() {return viewOpen ? 1 : 0;}, not() {return this;}, closest: () => dialog,
  addClass(name) {assert.equal(name, 'caInstallLogHidden', 'the open log is hidden with its own class'); viewOpen = false; return {find: () => ({empty() {}})};},
};
vm.runInNewContext(backCode, {
  document: {addEventListener(event, handler, capture) {assert.deepEqual([event, capture], ['click', true], 'clicks are caught before the dialog gets them'); clickDone = handler;}},
  $: () => ({closest(selector) {assert.equal(selector, '.sweet-alert button.confirm', 'only the confirm button of a dialog is caught'); return {closest: () => ({find: () => view})};}}),
});
const click = {target: {}, preventDefault() {}, stopImmediatePropagation() {stopped++;}};
clickDone(click);
assert.deepEqual([viewOpen, stopped, scrolled], [false, 1, 200], 'the log closes and the list returns to where it was');
assert.deepEqual(forgotten, ['caInstallLogsOpening'], 'an answer still on its way does not open it again');
clickDone(click);
assert.equal(stopped, 1, 'from the list, Done closes the dialog');
console.log('PASS: Done goes back to the list, then closes the dialog');
// The header button. Unraid needs a title, an icon and a function named after the file.
const capture = fs.readFileSync(path.join(root, 'ca_captureInstallLogs.page'), 'utf8');
const header = capture.split('\n---\n')[0];
assert.doesNotMatch(header, /^Link=/m, 'a page with a link has no button');
assert.match(header, /^Icon='file-text-o'$/m, 'the header button has an icon');
assert.match(header, /^Title='Install Logs'$/m, 'the header button has a title');
const opened = [];
const shared = {openChanges(...args) {opened.push(args.slice(0, 2));}, caHasInstallLogs: true, tr: text => 'CA ' + text};
vm.runInNewContext([
  clicks.match(/^function caInstallLogsOpenPopup\([^]*?^}/m)[0],
  capture.match(/^function ca_captureInstallLogs\([^]*?^}/m)[0],
  show, 'ca_captureInstallLogs(); caShowInstallLogs();',
].join('\n'), shared);
assert.deepEqual(opened, [['showInstallLog', '_(Install Logs)_'], ['showInstallLog', 'CA Install Logs']], 'the header button and CA open the same popup');
assert.match(capture, /<\?if \(!glob\('\/tmp\/caInstallLogs\/\*\.json'\)\):\?>\n<style id="caInstallLogsHeaderButtonHidden">\.nav-item\.ca_captureInstallLogs\{display:none!important\}<\/style>\n<\?endif;\?>/, 'hidden while there are no logs');
const paths = fs.readFileSync(path.join(root, 'include/paths.php'), 'utf8');
assert.match(paths, /'installLogs'\s*=> "\/tmp\/caInstallLogs"/, 'the page looks where the logs are saved');
console.log('PASS: the header button opens the list and hides without logs');
console.log('PASS: restored pages refresh install-log visibility for existing and missing logs');
for (const id of ['a1', null]) {
	let opened = 0;
	vm.runInNewContext(show + '\ncaShowInstallLogs();', {caHasInstallLogs: true, foregroundTaskId: id, tr: text => text, caInstallLogsOpenPopup() { opened++; }});
	assert.equal(opened, id ? 0 : 1, id ? 'the logs do not replace the window of a task' : 'the logs open when no task window is open');
}
