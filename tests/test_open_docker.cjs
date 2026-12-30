// Run with: node tests/test_open_docker.cjs
const { assert } = require('./chatty.cjs');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const page = fs.readFileSync(path.join(__dirname, '../source/community.applications/usr/local/emhttp/plugins/community.applications/Apps.page'), 'utf8');
const prepare = page.match(/^function caPrepareTaskWindow\([^]*?^}/m)[0];
for (const name of ['Docker', 'Plugin']) {
  const wrapper = page.match(new RegExp('^function ca_open' + name + '\\([^]*?^}', 'm'));
  assert.ok(wrapper, `CA ${name} wrapper must exist`);
  for (const override of [false, true]) {
    for (const options of [[], [1, 0], [0, 1]]) {
      let pending, forwarded;
      const context = vm.createContext({
        ca_done_override: override,
        $: () => ({removeClass() {}}),
        setTimeout(callback, delay) { assert.equal(delay, 500, `${name}: opening waits for the delay of 500 ms`); pending = callback; },
        caTaskStartDelay: 500,
        ['open' + name](...args) { forwarded = args; },
      });
      vm.runInContext(prepare + wrapper[0], context);
      context['ca_open' + name]('update_container example', 'Title', 'identifier', 'refresh', ...options);
      assert.equal(forwarded, undefined, 'Opening remains delayed');
      pending();
      assert.deepEqual(forwarded, ['update_container example', 'Title', 'identifier', 'refresh', options[0] ?? 0, options[1] ?? 0], `${name}: every argument is passed on, and missing options become 0`);
    }
  }
}
assert.equal((page.match(/\bopenDocker\s*\(/g) || []).length, 1, 'Only the wrapper may call openDocker directly');
console.log('PASS: Docker and plugin defaults, explicit options, unchanged options with automatic Done enabled, delayed forwarding, and wrapper-only Docker dispatch');
