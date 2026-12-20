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
const posts = [], timers = [];
let originals = 0, confirms = 0, restores = 0, hides = 0;
const $ = selector => ({
  html() {return selector === '#swaltext' ? dialog.innerHTML : '';},
  hasClass(name) {assert.equal(name, 'ca_done_override'); return auto;},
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

const minStart = page.indexOf('if ( typeof minimizeForegroundTask === "function" )');
assert.ok(minStart > 0);
let minimized = 0;
context.minimizeForegroundTask = () => {minimized++;};
vm.runInContext(page.slice(minStart, page.indexOf('\n}\n', minStart) + 3), context);
auto = true;
context.minimizeForegroundTask();
assert.equal(minimized, 1);
assert.equal(auto, false, 'Minimizing must not leave automatic dismissal on for the next task');
console.log('PASS: minimizing a task turns automatic dismissal off');
