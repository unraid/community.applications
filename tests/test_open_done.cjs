// Run with: node tests/test_open_done.cjs
const { assert } = require('./chatty.cjs');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const page = fs.readFileSync(path.join(__dirname,
  '../source/community.applications/usr/local/emhttp/plugins/community.applications/Apps.page'), 'utf8');
const start = page.indexOf('// ca_captureInstallLogs.page saves the log');
const code = page.slice(start, page.indexOf('\n/**', page.indexOf('const originalOpenDone = openDone;')));

let dialog = {task: '<b>Docker done</b>'};
let auto = true;
const timers = [], classes = new Set();
let showButton;
let closeRemoved = 0;
let originals = 0, confirms = 0, restores = 0, hides = 0, shown = 0;
const $ = selector => selector === context.document ? {on(name, fn) {assert.equal(name, 'caInstallLogsLogSaved', 'the page listens for the message that a log was saved'); showButton = fn;}} : ({
  hasClass(name) {assert.equal(name, 'ca_done_override', 'the page asks whether the dialog closes itself'); return auto;},
  addClass(name) {assert.equal(selector, 'body', 'the class is added to the page body'); classes.add(name);},
  removeClass(name) {
    if (selector === '.caInstallLogs,.caCreditsInstallLogs') {assert.equal(name, 'ca_hide', 'the button is shown by removing ca_hide'); shown++; return;}
    assert.equal(selector, 'body', 'the class is removed from the page body'); classes.delete(name);
  },
  remove() {assert.equal(selector, '.sweet-alert .nchan-close', 'an ended task can no longer be minimized'); closeRemoved++;},
  hide() {assert.equal(selector, 'button.confirm', 'only the confirm button of the dialog is hidden'); hides++;},
});
const context = {
  caHasInstallLogs: true, foregroundTaskId: 'a1', record: null, caTaskRecord: () => context.record,
  $, swal: {confirm() {confirms++;}},
  document: {getElementById(id) {assert.equal(id, 'swaltext', 'the finished text is read from the dialog'); return dialog;}},
  restoreSweetAlertConfirm() {restores++; auto = false;},
  openDone() {originals++; return true;},
  setTimeout(fn, delay) {assert.equal(delay, 3000, 'the dialog closes itself after three seconds'); timers.push(fn);},
};
vm.createContext(context);
vm.runInContext(code, context);

showButton();
assert.equal(shown, 1, 'a saved log shows the Install Logs button');
context.openDone('progress');
context.openDone('_DONE_');
context.openDone('_DONE_');
assert.equal(timers.length, 1, 'two done messages of a container start one timer');
timers.shift()();
assert.equal(confirms, 1, 'the container dialog is confirmed when the timer ends');
assert.equal(restores, 1, 'the container dialog gets its button back');

dialog = {task: '<b>Plugin done</b>'};
auto = true;
context.openDone('_DONE_');
context.openDone('_DONE_');
assert.equal(timers.length, 1, 'two done messages of a plugin start one timer');
timers.shift()();
assert.equal(confirms, 2, 'the plugin dialog is confirmed when the timer ends');
assert.equal(restores, 2, 'the plugin dialog gets its button back');

dialog = {task: '<b>Manual done</b>'};
context.openDone('_DONE_');
assert.equal(timers.length, 0, 'a dialog that is closed by hand starts no timer');
assert.equal(originals, 6, 'Unraid still gets all six messages');
assert.equal(hides, 2, 'Only automatic dialogs hide their button while waiting');

// ca_openPlugin and ca_openDocker reset this when a task starts.
context.donePending = null;
auto = true;
context.openDone('_DONE_');
dialog = {task: 'another dialog'};
timers.shift()();
assert.equal(confirms, 2, 'The timer must not confirm a dialog that replaced the finished task');
assert.equal(restores, 3, 'the button is given back although the dialog was replaced');
context.donePending = null;
auto = true;
context.openDone('_DONE_');
context.foregroundTaskId = 'b2';
auto = true;
timers.shift()();
assert.deepEqual([confirms, restores, auto], [2, 3, true], 'the timer leaves the window of another task alone');
context.foregroundTaskId = 'a1';
console.log('PASS: automatic dialogs confirm after three seconds unless replaced');

// A failed task may end with _ERROR_ alone, or with _DONE_ followed by _ERROR_.
const errorStart = page.indexOf('if ( typeof openError === "function" )');
assert.ok(errorStart > 0, 'the code for failed tasks is found in Apps.page');
let errors = 0;
context.openError = () => {errors++; return true;};
vm.runInContext(page.slice(errorStart, page.indexOf('\n}\n', errorStart) + 3), context);
context.donePending = null;
auto = true;
context.openError('_ERROR_');
context.openDone('_DONE_');
assert.equal(timers.length, 0, 'a failed task does not close itself');
console.log('PASS: a failed task stays open');

// Unraid before 7.4 has no task system, so a failed bulk install waits for its button there.
context.record = {func: 'installMultiPlugins', batch: {}};
context.donePending = null;
auto = true;
const restoresBefore = restores;
context.openError('_ERROR_');
assert.equal(timers.length, 0, 'without the task system a failed bulk install stays open');
assert.equal(restores, restoresBefore + 1, 'without the task system a failed bulk install gets its button back');
context.taskById = () => null;

// A failed bulk install closes itself, so the rest of the batch carries on.
for (const order of [['_ERROR_'], ['_ERROR_', '_ERROR_'], ['_DONE_', '_ERROR_'], ['_ERROR_', '_DONE_']]) {
  const name = order.join(' then ');
  const before = {confirms, restores, errors};
  context.record = {func: 'installMultiPlugins', batch: {}};
  context.donePending = null;
  auto = true;
  dialog = {task: name};
  for (const message of order) context[message === '_DONE_' ? 'openDone' : 'openError'](message);
  assert.equal(context.record.inWindow, true, name + ' is remembered as ended in its window');
  assert.equal(errors, before.errors + order.filter(message => message === '_ERROR_').length, name + ' still lets Unraid show the error');
  assert.equal(timers.length, 1, name + ' starts one timer');
  assert.equal(restores, before.restores, name + ' keeps the button hidden while waiting');
  timers.shift()();
  assert.equal(confirms, before.confirms + 1, name + ' closes the dialog of a bulk install');
  assert.equal(restores, before.restores + 1, name + ' gives back the button for the next dialog');
}
// One app installed from the sidebar has nothing to carry on with.
context.record = {func: 'installMultiPlugins', batch: {single: true}};
context.donePending = null;
auto = true;
context.openError('_ERROR_');
assert.equal(timers.length, 0, 'a failed single install stays open');
// The button was already given back, for example because the log could not be read.
context.record = {func: 'installMultiPlugins', batch: {}};
context.donePending = null;
auto = false;
context.openError('_ERROR_');
assert.equal(timers.length, 0, 'a bulk install that already has its button stays open');
// A task of another page, or of the update banner, has no record.
context.record = null;
context.donePending = null;
auto = true;
const errorsBefore = errors;
context.openError('_ERROR_');
assert.equal(errors, errorsBefore + 1, 'without a batch Unraid still shows the error');
assert.equal(timers.length, 0, 'without a batch a failed task stays open');
console.log('PASS: a failed bulk install closes itself and carries on');

// Each ending gives back the button.
for (const message of ['_DONE_', '_ERROR_']) {
  const before = {originals, confirms, restores};
  context.donePending = null;
  auto = message === '_DONE_';
  dialog = {task: message};
  context[message === '_DONE_' ? 'openDone' : 'openError'](message);
  if (message === '_DONE_') {
    timers.shift()();
    assert.equal(originals, before.originals + 1, 'Unraid still gets the done message');
    assert.equal(confirms, before.confirms + 1, 'the dialog still closes itself');
  }
  assert.equal(restores, before.restores + 1, message + ' still gives back the button');
}
console.log('PASS: finished and failed tasks give back their button');

// Release notes show the close button. Anything that starts or ends a task hides it again.
const calls = [];
context.openChanges = (...args) => { calls.push(args); return 'opened'; };
const changesStart = page.indexOf('const originalOpenChanges = openChanges;');
assert.ok(changesStart > 0, 'the code for release notes is found in Apps.page');
vm.runInContext(page.slice(changesStart, page.indexOf('\n};\n', changesStart) + 4), context);
const pick = name => page.match(new RegExp(`^function ${name}\\([\\s\\S]*?^\\}`, 'm'))[0];
vm.runInContext(pick('caPrepareTaskWindow') + pick('ca_openPlugin') + pick('ca_openDocker'), context);
context.caTaskStartDelay = 250;
// Only the two steps of a bulk install carry on.
for (const [open, callback, count] of [
  ['ca_openDocker', 'installMultiPlugins', 1], ['ca_openPlugin', 'actionCentre', 0],
  ['ca_openPlugin', 'verifyMultiInstall', 1], ['ca_openDocker', 'multiUpdatePlugins', 0],
  ['ca_openDocker', 'installMultiPlugins', 1], ['ca_openPlugin', 'postUninstallPlugin', 0],
  ['ca_openPlugin', 'verifyMultiInstall', 1], ['ca_openDocker', 'multiUninstallPlugins', 0],
]) {
  context.record = {func: callback, batch: {}};
  context.setTimeout = () => {};
  context[open]('command', 'title', '', callback);
  context.setTimeout = fn => timers.push(fn);
  auto = true;
  context.openError('_ERROR_');
  assert.equal(timers.splice(0).length, count, `a failed task that ends in ${callback} ${count ? 'closes itself' : 'stays open'}`);
}
assert.ok(closeRemoved > 0, 'the minimize button goes away when a task ends');
context.setTimeout = () => {};
context.record = null;
const clickOn = {};
const clicks = fs.readFileSync(path.join(__dirname,
  '../source/community.applications/usr/local/emhttp/plugins/community.applications/javascript/clickHandlers.js'), 'utf8');
vm.runInNewContext(clicks.match(/^\t\$\("body"\)\.on\("click", "\.(nchan-close|ca_PluginUpdateInstall)".*;$/mg).join('\n'), {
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
  assert.equal(context.openChanges('showchanges a.txt', 'Release Notes', '', 1), 'opened', `${name}: the release notes of Unraid still open`);
  assert.deepEqual(calls.pop(), ['showchanges a.txt', 'Release Notes', '', 1], 'the arguments are passed on');
  assert.ok(classes.has('caChangesOpen'), 'release notes show the close button');
  end();
  assert.ok(!classes.has('caChangesOpen'), name + ' hides the close button again');
}
context.openChanges('showchanges a.txt', 'Release Notes');
assert.equal(calls.pop().length, 2, 'missing arguments stay missing');
console.log('PASS: release notes can be closed, and tasks keep their close button hidden');
