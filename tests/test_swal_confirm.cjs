// Run with: node tests/test_swal_confirm.cjs
const { assert } = require('./chatty.cjs');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const page = fs.readFileSync(path.join(__dirname,
  '../source/community.applications/usr/local/emhttp/plugins/community.applications/Apps.page'), 'utf8');
const code = page.match(/swal\.confirm = function\(\) \{[^]*?\n\t\};/);
assert.ok(code, 'SweetAlert native confirm helper exists');
let clicks = 0;
const button = {disabled: false, click() {clicks++;}};
let dialog = {querySelector() {return button;}};
const ctx = {swal: {}, document: {querySelector() {return dialog;}}};
vm.createContext(ctx);
vm.runInContext(code[0], ctx);
assert.equal(ctx.swal.confirm(), true, 'confirming reports that the button was clicked');
assert.equal(clicks, 1, 'the button is clicked once');
button.disabled = true;
assert.equal(ctx.swal.confirm(), false, 'a disabled button is not confirmed');
dialog = null;
assert.equal(ctx.swal.confirm(), false, 'without a dialog there is nothing to confirm');
assert.equal(clicks, 1, 'neither of those clicked the button');
console.log('PASS: native SweetAlert confirm clicks only an enabled button in the active dialog');
