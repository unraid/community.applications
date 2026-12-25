// Run with: node tests/test_open_done.cjs
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const page = fs.readFileSync(path.join(__dirname,
  '../source/community.applications/usr/local/emhttp/plugins/community.applications/Apps.page'), 'utf8');
const start = page.indexOf('/** Append the output of the task dialog');
const code = page.slice(start, page.indexOf('\n/**', page.indexOf('const originalOpenDone = openDone;')));

let dialog = {innerHTML: '<b>Docker done</b>'};
let auto = true;
const posts = [], timers = [], classes = new Set();
let originals = 0, confirms = 0, restores = 0, hides = 0;
const $ = selector => ({
  html() {return selector === '#swaltext' ? dialog.innerHTML : '';},
  hasClass(name) {assert.equal(name, 'ca_done_override'); return auto;},
  addClass(name) {assert.equal(selector, 'body'); classes.add(name);},
  removeClass(name) {assert.equal(selector, 'body'); classes.delete(name);},
  hide() {assert.equal(selector, 'button.confirm'); hides++;},
});
const context = {
  $, swal: {confirm() {confirms++;}},
  document: {getElementById(id) {assert.equal(id, 'swaltext'); return dialog;}},
  restoreSweetAlertConfirm() {restores++; auto = false;},
  postNoSpin(options) {assert.equal(options.action, 'saveInstallLog'); posts.push(options.contents);},
  openDone() {originals++; return true;},
  setTimeout(fn, delay) {assert.equal(delay, 3000); timers.push(fn);},
};
vm.createContext(context);
vm.runInContext(code, context);

context.openDone('progress');
assert.equal(posts.length, 0);
context.openDone('_DONE_');
context.openDone('_DONE_');
assert.deepEqual(posts, ['<b>Docker done</b>']);
assert.equal(timers.length, 1);
timers.shift()();
assert.equal(confirms, 1);
assert.equal(restores, 1);

dialog = {innerHTML: '<b>Plugin done</b>'};
auto = true;
context.openDone('_DONE_');
context.openDone('_DONE_');
assert.deepEqual(posts, ['<b>Docker done</b>', '<b>Plugin done</b>']);
assert.equal(timers.length, 1);
timers.shift()();
assert.equal(confirms, 2);
assert.equal(restores, 2);

dialog = {innerHTML: '<b>Manual done</b>'};
context.openDone('_DONE_');
assert.deepEqual(posts, ['<b>Docker done</b>', '<b>Plugin done</b>', '<b>Manual done</b>']);
assert.equal(timers.length, 0);
assert.equal(originals, 6);
assert.equal(hides, 2, 'Only automatic dialogs hide their button while waiting');

// ca_openPlugin and ca_openDocker reset this when a task starts.
context.donePending = null;
auto = true;
context.openDone('_DONE_');
dialog = {innerHTML: 'another dialog'};
timers.shift()();
assert.equal(confirms, 2, 'The timer must not confirm a dialog that replaced the finished task');
assert.equal(restores, 3);
console.log('PASS: each Done dialog saves once; automatic dialogs confirm after three seconds unless replaced');

// A failed task may end with _ERROR_ alone, or with _DONE_ followed by _ERROR_.
const errorStart = page.indexOf('if ( typeof openError === "function" )');
assert.ok(errorStart > 0);
context.openError = () => true;
vm.runInContext(page.slice(errorStart, page.indexOf('\n}\n', errorStart) + 3), context);
posts.length = 0;
for (const order of [['_ERROR_'], ['_DONE_', '_ERROR_'], ['_ERROR_', '_DONE_']]) {
  context.donePending = null;
  auto = false;
  dialog = {innerHTML: order.join()};
  for (const message of order) { context.openDone(message); context.openError(message); }
  assert.deepEqual(posts.splice(0), [order.join()], order.join() + ' saves the log exactly once');
}
console.log('PASS: a failed task saves its log once');

// Release notes show the close button. Anything that starts or ends a task hides it again.
const calls = [];
context.openChanges = (...args) => { calls.push(args); return 'opened'; };
const changesStart = page.indexOf('const originalOpenChanges = openChanges;');
assert.ok(changesStart > 0);
vm.runInContext(page.slice(changesStart, page.indexOf('\n};\n', changesStart) + 4), context);
const pick = name => page.match(new RegExp(`^function ${name}\\([\\s\\S]*?^\\}`, 'm'))[0];
vm.runInContext(pick('ca_openPlugin') + pick('ca_openDocker'), context);
context.setTimeout = () => {};
context.caTaskStartDelay = 250;
const clickOn = {};
const clicks = fs.readFileSync(path.join(__dirname,
  '../source/community.applications/usr/local/emhttp/plugins/community.applications/javascript/clickHandlers.js'), 'utf8');
vm.runInNewContext(clicks.match(/^\t\$\("body"\)\.on\("click", "\.(nchan-close|ca_PluginUpdateInstall)".*$/mg).join('\n'), {
  $: () => ({on(event, selector, handler) {clickOn[selector] = handler;}, removeClass(name) {classes.delete(name);}}),
});
const enders = {
  openDone: () => { context.donePending = null; context.openDone('_DONE_'); },
  openError: () => context.openError('_ERROR_'),
  ca_openPlugin: () => context.ca_openPlugin('plugin update', 'Update', 'a.plg', ''),
  ca_openDocker: () => context.ca_openDocker('update', 'Update', '', ''),
  'the update banner': () => clickOn['.ca_PluginUpdateInstall'](),
  'the close button': () => clickOn['.nchan-close'](),
};
auto = false;
for (const [name, end] of Object.entries(enders)) {
  assert.equal(context.openChanges('showchanges a.txt', 'Release Notes', '', 1), 'opened');
  assert.deepEqual(calls.pop(), ['showchanges a.txt', 'Release Notes', '', 1], 'the arguments are passed on');
  assert.ok(classes.has('caChangesOpen'), 'release notes show the close button');
  end();
  assert.ok(!classes.has('caChangesOpen'), name + ' hides the close button again');
}
context.openChanges('showchanges a.txt', 'Release Notes');
assert.equal(calls.pop().length, 2, 'missing arguments stay missing');
console.log('PASS: release notes can be closed, and tasks keep their close button hidden');
