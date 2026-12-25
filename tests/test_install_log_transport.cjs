// Run with: node tests/test_install_log_transport.cjs
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const root = path.join(__dirname, '../source/community.applications/usr/local/emhttp/plugins/community.applications');
const helpers = fs.readFileSync(path.join(root, 'javascript/helpers.js'), 'utf8');
const page = fs.readFileSync(path.join(root, 'Apps.page'), 'utf8');
const postCode = helpers.slice(helpers.indexOf('function postNoSpin('), helpers.indexOf('function overrideSweetAlertConfirm('));
const start = page.indexOf('/** Append the output of the task dialog');
const doneCode = page.slice(start, page.indexOf('\n/**', page.indexOf('const originalOpenDone = openDone;')));
for (const outcome of ['success', 'failure', 'feed-reset', 'pending', 'replaced']) {
  const successCallbacks = [], failureCallbacks = [], events = [], timers = [];
  let requests = 0, payload, hidden = false;
  const dialog = {innerHTML: '<b>completed output</b>', innerText: 'completed output'};
  let openDialog = dialog;
  const xhr = {
    done(fn) { successCallbacks.push(fn); return this; },
    fail(fn) { failureCallbacks.push(fn); return this; },
  };
  const $ = selector => ({html() {return selector === '#swaltext' ? dialog.innerHTML : '';}, hasClass() {return true;}, removeClass() {}, hide() {hidden = selector === 'button.confirm';}});
  $.post = (url, options) => { requests++; payload = options; return xhr; };
  const context = {
    $, window: {caFeedTrackingArmed: true}, data: {tabId: 'test-tab-123', quittingUpdate: false},
    execURL: '/exec.php', postCount: 0, ca_done_override: true, swal: {confirm() {events.push('click');}},
    restoreSweetAlertConfirm() {}, document: {getElementById() {return openDialog;}}, console: {error() {}},
    caDebug() {}, tr: text => text, caBlockViewportForReload() {},
    caShowFatalErrorBanner() {events.push('error-banner');},
    caHandleMemoryRaised: () => false,
    caAppendFatalActionDetail() {}, caAppendPhpLogTail() {},
    openDone() {events.push('original'); return true;},
    setTimeout(fn, delay) {assert.equal(delay, 3000); timers.push(fn);},
  };
  vm.createContext(context);
  vm.runInContext(postCode + '\n' + doneCode, context);
  context.openDone('_DONE_');
  assert.equal(requests, 1, 'DONE immediately calls the actual postNoSpin/post chain');
  assert.equal(payload.action, 'saveInstallLog');
  assert.equal(payload.contents, '<b>completed output</b>');
  assert.equal(payload.noSpinner, true);
  assert.equal(payload.caFeedCheck, true, 'Log saves follow the same feed-staleness guard as other requests');
  assert.deepEqual(events, ['original'], 'Completion must proceed before any save response');
  if (outcome === 'failure') failureCallbacks.forEach(fn => fn({status: 500}));
  else if (outcome === 'success') successCallbacks.forEach(fn => fn({saved: true}));
  else if (outcome === 'feed-reset') successCallbacks.forEach(fn => fn({feedUpdated: true}));
  assert(events.includes('original'), 'Save outcome must not block Done');
  assert.equal(timers.length, 1);
  context.openDone('_DONE_');
  assert.equal(requests, 1, 'Repeated DONE must not send a second request');
  assert.equal(hidden, true, 'Done must stay hidden until the dialog closes itself');
  if (outcome === 'replaced') openDialog = {};
  timers[0]();
  assert.equal(events.includes('click'), outcome !== 'replaced', 'Only the finished task dialog may be confirmed');
}
console.log('PASS: success, failure, feed reset, and pending saves do not block Done or its three-second autoclick');
