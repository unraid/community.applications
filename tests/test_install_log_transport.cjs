// Run with: node tests/test_install_log_transport.cjs
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const root = path.join(__dirname, '../source/community.applications/usr/local/emhttp/plugins/community.applications');
const helpers = fs.readFileSync(path.join(root, 'javascript/helpers.js'), 'utf8');
const page = fs.readFileSync(path.join(root, 'Apps.page'), 'utf8');
const postCode = helpers.slice(helpers.indexOf('function postNoSpin('), helpers.indexOf('/**\n * Per-tab session-storage'));
const start = page.indexOf('const originalOpenDone = openDone;');
const doneCode = page.slice(start, page.indexOf('\n/**', start));
for (const failed of [true, false]) {
  const successCallbacks = [], failureCallbacks = [], events = [], timers = [];
  let requests = 0, payload;
  const dialog = {innerText: 'completed output'};
  const xhr = {
    done(fn) { successCallbacks.push(fn); return this; },
    fail(fn) { failureCallbacks.push(fn); return this; },
  };
  const $ = () => ({hide() {events.push('hide');}, trigger() {events.push('click');}, is() {return true;}});
  $.post = (url, options) => { requests++; payload = options; return xhr; };
  const context = {
    $, window: {caFeedTrackingArmed: true}, data: {tabId: 'test-tab-123', quittingUpdate: false},
    execURL: '/exec.php', postCount: 0, ca_done_override: true,
    document: {getElementById() {return dialog;}}, console: {error() {}},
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
  assert.equal(payload.noSpinner, true);
  assert.equal(payload.caFeedCheck, true, 'Log saves follow the same feed-staleness guard as other requests');
  assert.deepEqual(events, [], 'Completion must wait for the save');
  if (failed) failureCallbacks.forEach(fn => fn({status: 500}));
  else successCallbacks.forEach(fn => fn({saved: true}));
  assert(events.includes('original'), 'HTTP failure must still enable manual Done');
  assert.equal(timers.length, failed ? 0 : 1);
  context.openDone('_DONE_');
  assert.equal(requests, 1, 'Repeated DONE must not send a second request');
  if (!failed) timers[0]();
  assert.equal(events.includes('click'), !failed);
}
console.log('PASS: actual postNoSpin transport failure settles manual Done; success retains save-first delayed autoclick');
