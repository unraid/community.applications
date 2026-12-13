// Run with: node tests/test_search_focus.cjs
const assert = require('node:assert/strict');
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
    assert.equal(selector, 'div.spinner, .sweet-alert');
    return {hide() {cleanupCalls++;}};
  },
};
vm.createContext(ctx);
vm.runInContext(code[0], ctx);

// updateDisplay calls this on every results refresh, including slow typing.
ctx.myCloseAlert(true);
ctx.myCloseAlert(true);
assert.equal(focused, 'search', 'refresh without an alert must preserve search focus');
assert.equal(closeCalls, 0);
assert.equal(cleanupCalls, 2, 'spinner cleanup must still run');
assert.equal(enableCalls, 2, 'search must still be enabled');

alertVisible = true;
ctx.myCloseAlert(true);
assert.equal(closeCalls, 1, 'an open alert must close normally');
assert.equal(focused, 'previous alert opener');
focused = 'another control';
ctx.myCloseAlert();
assert.equal(focused, 'another control', 'later cleanup must not steal focus either');
assert.equal(closeCalls, 1);
assert.equal(cleanupCalls, 4);
assert.equal(enableCalls, 4);
console.log('PASS: display refresh preserves focus without an alert; open alerts still close');
