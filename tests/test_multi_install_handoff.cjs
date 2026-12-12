// Run with: node tests/test_multi_install_handoff.cjs
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const page = fs.readFileSync(path.join(__dirname,
  '../source/community.applications/usr/local/emhttp/plugins/community.applications/Apps.page'), 'utf8');
function source(name) {
  const match = page.match(new RegExp('^function ' + name + '\\([^]*?^}', 'm'));
  if (!match && name === 'installMultiPlugins') return '';
  assert.ok(match, `${name} must exist`);
  return match[0].replace(/<\?tr\(["']([^"']*)["']\);?\?>/g, '$1');
}
function harness(selected) {
  const calls = [];
  let confirm;
  const $ = () => ({css() {return this;}, text(value) {return {html() {return value;}};}});
  $.each = (items, fn) => items.forEach((item, i) => fn(i, item));
  const ctx = vm.createContext({
    $, ca_done_override: false,
    getSelectedApps: () => selected,
    cookiesEnabled: () => true, caSessSet() {}, caSessGet() {return '';}, caSessRemove() {}, saveState() {},
    installSort: () => 0,
    disableSearch() {}, enableSearch() {}, myCloseAlert() {}, clearMultiInstall() {calls.push('clear');},
    overrideSweetAlertConfirm() {calls.push('overrideConfirm');},
    hidePluginPending(url) {calls.push(['hide', url]);},
    refreshDisplay() {calls.push('refresh');}, previousApps() {calls.push('previousApps');}, actionCentre() {calls.push('actionCentre');},
    tr: text => text, sprintf: (text, ...values) => text.replace(/%s/g, () => values.shift()),
    makePlural: text => text,
    swal(options, callback) {confirm = callback;},
    setTimeout(fn) {fn();},
    post(options, callback) {
      calls.push(['post', options.action]);
      callback(options.action === 'checkMultiPortConflicts' ? {conflicts: []} : {saved: true});
    },
    ca_openDocker(command, title, plugin, callback) {calls.push(['docker', command, callback]);},
    ca_openPlugin(command, title, plugin, callback) {calls.push(['plugin', command, callback]);},
  });
  vm.runInContext("String.prototype.basename = function() { return this.split('/').pop(); };", ctx);
  vm.runInContext('var caMultiPluginInstall = {plugin: "", pluginCount: 0, pluginArray: []};', ctx);
  for (const name of ['installMulti', 'installMultiPlugins']) {
    const code = source(name);
    if (code) vm.runInContext(code, ctx);
  }
  return {ctx, calls, accept() {assert.ok(confirm); confirm(true);}};
}

{
  const h = harness({plugin: ['https://example.test/one.plg'], docker: ['container'], language: []});
  h.ctx.installMulti(); h.accept();
  assert.equal(h.calls.find(c => Array.isArray(c) && c[0] === 'docker')[2], 'installMultiPlugins');
  assert.equal(h.calls.some(c => Array.isArray(c) && c[0] === 'plugin'), false);
  h.ctx.installMultiPlugins();
  assert.deepEqual(h.calls.filter(c => Array.isArray(c) && c[0] === 'post').map(c => c[1]),
    ['checkMultiPortConflicts', 'saveMultiPluginPending']);
  assert.deepEqual(h.calls.find(c => Array.isArray(c) && c[0] === 'plugin'),
    ['plugin', 'multiplugin install https://example.test/one.plg*', 'previousApps']);
}
{
  const h = harness({plugin: [], docker: ['container'], language: []});
  h.ctx.installMulti(); h.accept(); h.ctx.installMultiPlugins();
  assert.ok(h.calls.includes('previousApps'), 'Docker-only install returns to Previous Apps without empty plugin install');
  assert.equal(h.calls.some(c => Array.isArray(c) && c[0] === 'plugin'), false);
}
{
  const h = harness({plugin: ['https://example.test/one.plg'], docker: [], language: []});
  h.ctx.installMulti(); h.accept();
  assert.equal(h.calls.some(c => Array.isArray(c) && c[0] === 'docker'), false);
  assert.deepEqual(h.calls.find(c => Array.isArray(c) && c[0] === 'plugin'),
    ['plugin', 'multiplugin install https://example.test/one.plg*', 'previousApps']);
}
console.log('PASS: Docker and plugin bulk install handoffs without reload');
