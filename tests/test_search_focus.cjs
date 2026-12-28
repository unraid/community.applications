// Run with: node tests/test_search_focus.cjs
const { assert } = require('./chatty.cjs');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const helpers = fs.readFileSync(path.join(__dirname,
  '../source/community.applications/usr/local/emhttp/plugins/community.applications/javascript/helpers.js'), 'utf8');
const code = helpers.match(/function myCloseAlert\(force=false\) \{[^]*?\n\}/);
assert.ok(code, 'alert cleanup helper exists');

let alertVisible = false;
let focused = 'search';
let closeCalls = 0;
let cleanupCalls = 0;
let enableCalls = 0;
const ctx = {
  swal: {close() {
    closeCalls++;
    // Legacy SweetAlert restores the element focused before the last alert.
    focused = 'previous alert opener';
    alertVisible = false;
  }},
  enableSearch() {enableCalls++;},
  $(selector) {
    if (selector === '.sweet-alert:visible') return {length: alertVisible ? 1 : 0};
    assert.equal(selector, 'div.spinner, .sweet-alert', 'only the spinner and the alert are hidden');
    return {hide() {cleanupCalls++;}};
  },
};
vm.createContext(ctx);
vm.runInContext(code[0], ctx);

// updateDisplay calls this on every results refresh, including slow typing.
ctx.myCloseAlert(true);
ctx.myCloseAlert(true);
assert.equal(focused, 'search', 'refresh without an alert must preserve search focus');
assert.equal(closeCalls, 0, 'no alert is closed when none is open');
assert.equal(cleanupCalls, 2, 'spinner cleanup must still run');
assert.equal(enableCalls, 2, 'search must still be enabled');

alertVisible = true;
ctx.myCloseAlert(true);
assert.equal(closeCalls, 1, 'an open alert must close normally');
assert.equal(focused, 'previous alert opener', 'closing an alert gives the focus back to what opened it');
focused = 'another control';
ctx.myCloseAlert();
assert.equal(focused, 'another control', 'later cleanup must not steal focus either');
assert.equal(closeCalls, 1, 'the alert is closed only once');
assert.equal(cleanupCalls, 4, 'the spinner is hidden on every refresh');
assert.equal(enableCalls, 4, 'search is enabled on every refresh');
console.log('PASS: display refresh preserves focus without an alert; open alerts still close');
