// Run with: node tests/test_install_log_transport.cjs
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const root = path.join(__dirname, '../source/community.applications/usr/local/emhttp/plugins/community.applications');
const helpers = fs.readFileSync(path.join(root, 'javascript/helpers.js'), 'utf8');
const page = fs.readFileSync(path.join(root, 'Apps.page'), 'utf8');
const postCode = helpers.slice(helpers.indexOf('function postNoSpin('), helpers.indexOf('function overrideSweetAlertConfirm('));
const start = page.indexOf('const originalOpenDone = openDone;');
const doneCode = page.slice(start, page.indexOf('\n/**', start));
for (const outcome of ['success', 'failure', 'feed-reset', 'pending']) {
  const successCallbacks = [], failureCallbacks = [], events = [], timers = [];
  let requests = 0, payload;
  const dialog = {innerHTML: '<b>completed output</b>', innerText: 'completed output'};
  const xhr = {
    done(fn) { successCallbacks.push(fn); return this; },
    fail(fn) { failureCallbacks.push(fn); return this; },
  };
  const $ = selector => ({html() {return selector === '#swaltext' ? dialog.innerHTML : '';}, hasClass() {return true;}});
  $.post = (url, options) => { requests++; payload = options; return xhr; };
  const context = {
    $, window: {caFeedTrackingArmed: true}, data: {tabId: 'test-tab-123', quittingUpdate: false},
    execURL: '/exec.php', postCount: 0, ca_done_override: true, swal: {confirm() {events.push('click');}},
    restoreSweetAlertConfirm() {}, document: {getElementById() {return dialog;}}, console: {error() {}},
    caDebug() {}, tr: text => text, caBlockViewportForReload() {},
    caShowFatalErrorBanner() {events.push('error-banner');},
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
  timers[0]();
  assert.equal(events.includes('click'), true);
}
console.log('PASS: success, failure, feed reset, and pending saves do not block Done or its three-second autoclick');
