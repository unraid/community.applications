// Run with: node tests/test_open_plugin.cjs
const { assert } = require('./chatty.cjs');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const page = fs.readFileSync(path.join(__dirname, '../source/community.applications/usr/local/emhttp/plugins/community.applications/Apps.page'), 'utf8');
const wrapper = page.match(/^function ca_openPlugin\([^]*?^}/m);
assert.ok(wrapper, 'CA plugin wrapper must exist');
const prepare = page.match(/^function caPrepareTaskWindow\([^]*?^}/m)[0];
const timers = [];
const calls = [];
const context = vm.createContext({
  ca_done_override: false,
  $: () => ({removeClass() {}}),
  setTimeout(callback, delay) { timers.push({callback, delay}); },
  caTaskStartDelay: 500,
  openPlugin(...args) { calls.push(args); },
});
vm.runInContext(prepare + wrapper[0], context);
for (const [args, expected] of [
  [['plugin install example.plg', 'Install', '', 'refresh'], ['downloadPlugin plugin install example.plg', 'Install', '', 'refresh', 0, 0]],
  [['plugin remove example.plg', 'Remove', 'example', 'refresh', 1, 0], ['plugin remove example.plg', 'Remove', 'example', 'refresh', 1, 0]],
  [['plugin update example.plg', 'Update', '', '', 0, 1], ['plugin update example.plg', 'Update', '', '', 0, 1]],
]) {
  context.ca_openPlugin(...args);
  assert.equal(calls.length, 0, 'Opening must remain delayed');
  assert.equal(timers.length, 1, `${args[1]}: one timer is started`);
  const timer = timers.shift();
  assert.equal(timer.delay, 500, `${args[1]}: opening waits for the delay of 500 ms`);
  timer.callback();
  assert.deepEqual(calls.shift(), expected, 'Forward start/button options and preserve the download wrapper');
}
console.log('PASS: default and explicit plugin options, download wrapping, and delayed opening');
