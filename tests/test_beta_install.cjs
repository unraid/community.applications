// Run with: node tests/test_beta_install.cjs [Apps.page]
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const page = fs.readFileSync(process.argv[2] || path.join(__dirname, '../source/community.applications/usr/local/emhttp/plugins/community.applications/Apps.page'), 'utf8');
const url = 'https://raw.githubusercontent.com/unraid/community.applications/next/plugins/community.applications.plg';
const timers = [];
const calls = [];
const classes = [];
let reloads = 0;
let answer;
const context = vm.createContext({
	donePending: {},
	ca_done_override: false,
	$: () => ({toggleClass(name, enabled) { classes.push([name, enabled]); }}),
	window: {location: {reload() { reloads++; }}},
	swal(options, callback) { answer = callback; },
	setTimeout(callback, delay) { timers.push({callback, delay}); },
	openPlugin(...args) { calls.push(args); },
});
for (const name of ['caSetDoneOverride', 'ca_openPlugin', 'tryCABeta', 'reloadAfterCABeta']) {
	const source = page.match(new RegExp('^function ' + name + '\\([^]*?^}', 'm'));
	assert.ok(source, name + ' exists');
	vm.runInContext(source[0].replace(/<\?tr\('([^']*)'\);\?>/g, '$1'), context);
}
context.tryCABeta();
answer(false);
assert.equal(timers.length + calls.length + classes.length, 0, 'Cancel must not install anything');
context.tryCABeta();
answer(true);
assert.equal(context.ca_done_override, true, 'The install window closes itself');
assert.deepEqual(classes, [['ca_done_override', true]]);
assert.equal(context.donePending, null, 'An earlier task must not block this one');
assert.equal(calls.length, 0, 'Let the popup close before the install window opens');
assert.equal(timers.length, 1);
assert.equal(timers[0].delay, 250);
timers[0].callback();
assert.equal(calls.length, 1);
const [command, , , callback, start] = calls[0];
// downloadPlugin drops everything after the URL, so the command must go straight to plugin.
assert.equal(command, 'plugin install ' + url + ' force', 'plugin must receive force');
// Before 7.4 a start of 0 does nothing while any other plugin command, such as an update check, is running.
assert.equal(start, 1, 'A running update check must not block the install');
assert.equal(typeof context[callback], 'function', 'The callback exists');
context[callback]();
assert.equal(reloads, 1, 'The page reloads into the beta');
console.log('PASS: the beta popup runs plugin directly with force, and cancel does nothing');
