// Run with: node tests/test_multi_install_handoff.cjs
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const page = fs.readFileSync(path.join(__dirname,
  '../source/community.applications/usr/local/emhttp/plugins/community.applications/Apps.page'), 'utf8');
function source(name) {
  const match = page.match(new RegExp('^function ' + name + '\\([^]*?^}', 'm'));
  if (!match && ['installMultiPlugins', 'verifyMultiInstall'].includes(name)) return '';
  assert.ok(match, `${name} must exist`);
  return match[0].replace(/<\?tr\(["']([^"']*)["']\);?\?>/g, '$1');
}
function harness(selected, verification = {missing: []}, conflicts = []) {
  const calls = [];
  let confirm;
  const alerts = [];
  const requests = [];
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
    swal(options, callback) {alerts.push(options); confirm = callback;},
    setTimeout(fn) {fn();},
    post(options, callback) {
      calls.push(['post', options.action]);
      requests.push(options);
      if (verification !== 'network' || options.action !== 'verifyMultiInstall') callback(options.action === 'checkMultiPortConflicts' ? {conflicts} : options.action === 'verifyMultiInstall' ? verification : {saved: true});
      return {fail(fn) {if (verification === 'network' && options.action === 'verifyMultiInstall') fn();}};
    },
    ca_openDocker(command, title, plugin, callback) {calls.push(['docker', command, callback]);},
    ca_openPlugin(command, title, plugin, callback) {calls.push(['plugin', command, callback]);},
  });
  vm.runInContext("String.prototype.basename = function() { return this.split('/').pop(); };", ctx);
  vm.runInContext('var caMultiPluginInstall = {plugin: "", pluginCount: 0, pluginArray: []};', ctx);
  for (const name of ['installMulti', 'installMultiPlugins', 'verifyMultiInstall']) {
    const code = source(name);
    if (code) vm.runInContext(code, ctx);
  }
  return {ctx, calls, alerts, requests, accept() {assert.ok(confirm); confirm(true);}};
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
    ['plugin', 'multiplugin install https://example.test/one.plg*', 'verifyMultiInstall']);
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
    ['plugin', 'multiplugin install https://example.test/one.plg*', 'verifyMultiInstall']);
}
console.log('PASS: Docker and plugin bulk install handoffs without reload');

{
  const h = harness({plugin: ['https://example.test/one.plg'], docker: ['container'], language: []}, {missing: ['container', '<test>.plg']});
  h.ctx.installMulti(); h.accept(); h.ctx.installMultiPlugins();
  assert.equal(h.requests.some(r => r.action === 'verifyMultiInstall'), false, 'wait for plugins');
  h.ctx.verifyMultiInstall();
  const request = h.requests.find(r => r.action === 'verifyMultiInstall');
  assert.deepEqual(JSON.parse(request.apps), {docker: ['container'], plugin: ['https://example.test/one.plg']});
  const alert = h.alerts.at(-1);
  assert.match(alert.text, /container\n<test>\.plg/);
  assert.match(alert.text, /Install Logs/);
  assert.equal(alert.html, false);
  assert.equal(h.calls.includes('previousApps'), false, 'refresh cannot dismiss warning');
  h.accept();
  assert.ok(h.calls.includes('previousApps'));
  h.ctx.verifyMultiInstall();
  assert.equal(h.requests.filter(r => r.action === 'verifyMultiInstall').length, 1);
}
{
  const h = harness({plugin: [], docker: ['skip', 'install'], language: []}, {missing: []}, [{name: 'skip'}]);
  h.ctx.installMulti(); h.accept(); h.accept(); h.ctx.installMultiPlugins();
  assert.deepEqual(JSON.parse(h.requests.find(r => r.action === 'verifyMultiInstall').apps).docker, ['install']);
  assert.ok(h.calls.includes('previousApps'));
}
{
  const h = harness({plugin: ['https://example.test/one.plg'], docker: [], language: []}, {});
  h.ctx.installMulti(); h.accept(); h.ctx.verifyMultiInstall();
  assert.match(h.alerts.at(-1).title, /Unable to verify/);
  assert.match(h.alerts.at(-1).text, /Install Logs/);
}
console.log('PASS: final verification, missing-app warning, skipped apps, and invalid response');

{
  const h = harness({plugin: [], docker: ['container'], language: []}, 'network');
  h.ctx.installMulti(); h.accept(); h.ctx.installMultiPlugins();
  assert.match(h.alerts.at(-1).title, /Unable to verify/);
  assert.match(h.alerts.at(-1).text, /Install Logs/);
}
