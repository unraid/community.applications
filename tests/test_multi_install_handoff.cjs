// Run with: node tests/test_multi_install_handoff.cjs
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const page = fs.readFileSync(path.join(__dirname,
  '../source/community.applications/usr/local/emhttp/plugins/community.applications/Apps.page'), 'utf8');
function source(name) {
  const match = page.match(new RegExp('^function ' + name + '\\([^]*?^}', 'm'));
  assert.ok(match, `${name} must exist`);
  return match[0].replace(/<\?tr\(["']([^"']*)["']\);?\?>/g, '$1').replace("<?=CA_PATHS['pluginProxy']?>", 'https://proxy.test/');
}
function harness(selected, verification = {missing: []}, conflicts = [], {category = '', sidebar = '/sidebar/path', existing = [], hold = false, checkFails = false} = {}) {
  const calls = [], tasks = [], held = [];
  let confirm;
  const alerts = [];
  const requests = [];
  const $ = () => ({css() {return this;}, data() {return category;}, filter() {return this;}, show() {return this;}, text(value) {return {html() {return value;}};}});
  $.each = (items, fn) => items.forEach((item, i) => fn(i, item));
  const ctx = vm.createContext({
    $, ca_done_override: false,
    getSelectedApps: () => selected,
    cookiesEnabled: () => true, caSessSet() {}, caSessGet(key) {return key === 'sidebarAppPath' ? ctx.sidebar : 'App';}, sidebar, stripTags: text => text, data: {},
    closeSidebar() {calls.push('closeSidebar');}, OpenSidebarAndRefreshDisplay() {calls.push('sidebarRefresh');},
    showSidebarApp(path, name, onShown) {calls.push(['sidebar', path]); onShown();}, caShowInstallLogs() {calls.push('logs');}, caSessRemove() {}, saveState() {},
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
      if (options.action === 'checkMultiPortConflicts' && checkFails) return {fail(fn) {fn();}};
      if (options.action === 'checkMultiPortConflicts' && hold) {held.push(() => callback({conflicts, existing})); return {fail() {}};}
      if (verification !== 'network' || options.action !== 'verifyMultiInstall') callback(options.action === 'checkMultiPortConflicts' ? {conflicts, existing} : options.action === 'verifyMultiInstall' ? verification : {saved: true});
      return {fail(fn) {if (verification === 'network' && options.action === 'verifyMultiInstall') fn();}};
    },
    ca_openDocker(command, title, plugin, callback) {tasks.push([callback, plugin]); calls.push(['docker', command, callback]);},
    ca_openPlugin(command, title, plugin, callback) {tasks.push([callback, plugin]); calls.push(['plugin', command, callback]);},
  });
  vm.runInContext("String.prototype.basename = function() { return this.split('/').pop(); };", ctx);
  vm.runInContext('var caInstallBatches = {}; var caInstallBatchCount = 0; var caCheckingInstall = false;', ctx);
  ctx.window = ctx;
  $.trim = text => (text || '').trim();
  for (const name of ['installMulti', 'caStartInstallBatch', 'caAddInstallBatch', 'installMultiPlugins', 'verifyMultiInstall',
    'actuallyInstallPlugin', 'reinstallDocker', 'caInstallFailed', 'caShowFailedInstallLog']) {
    vm.runInContext(source(name), ctx);
  }
  // finish(n) runs the completion callback of the nth started task, as the webGUI does.
  const finish = (n = tasks.length - 1) => ctx[tasks[n][0]](tasks[n][1]);
  return {ctx, calls, alerts, requests, tasks, held, finish, accept() {assert.ok(confirm); confirm(true);}};
}

{
  const h = harness({plugin: ['https://example.test/one.plg'], docker: ['container'], language: []});
  h.ctx.installMulti(); h.accept();
  assert.equal(h.calls.find(c => Array.isArray(c) && c[0] === 'docker')[2], 'installMultiPlugins');
  assert.equal(h.calls.some(c => Array.isArray(c) && c[0] === 'plugin'), false);
  h.finish();
  assert.deepEqual(h.calls.filter(c => Array.isArray(c) && c[0] === 'post').map(c => c[1]),
    ['checkMultiPortConflicts', 'saveMultiPluginPending']);
  assert.deepEqual(h.calls.find(c => Array.isArray(c) && c[0] === 'plugin'),
    ['plugin', 'multiplugin install https://example.test/one.plg*', 'verifyMultiInstall']);
}
{
  const h = harness({plugin: [], docker: ['container'], language: []});
  h.ctx.installMulti(); h.accept(); h.finish();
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
  h.ctx.installMulti(); h.accept(); h.finish();
  assert.equal(h.requests.some(r => r.action === 'verifyMultiInstall'), false, 'wait for plugins');
  h.finish();
  const request = h.requests.find(r => r.action === 'verifyMultiInstall');
  assert.deepEqual(JSON.parse(request.apps), {docker: ['container'], plugin: ['https://example.test/one.plg']});
  const alert = h.alerts.at(-1);
  assert.match(alert.text, /container\n<test>\.plg/);
  assert.match(alert.text, /Install Logs/);
  assert.equal(alert.html, false);
  assert.equal(h.calls.includes('previousApps'), false, 'refresh cannot dismiss warning');
  h.accept();
  assert.ok(h.calls.includes('previousApps'));
  h.finish();
  assert.equal(h.requests.filter(r => r.action === 'verifyMultiInstall').length, 1);
}
{
  const h = harness({plugin: [], docker: ['skip', 'install'], language: []}, {missing: []}, [{name: 'skip'}]);
  h.ctx.installMulti(); h.accept(); h.accept(); h.finish();
  assert.deepEqual(JSON.parse(h.requests.find(r => r.action === 'verifyMultiInstall').apps).docker, ['install']);
  assert.ok(h.calls.includes('previousApps'));
}
{
  const h = harness({plugin: ['https://example.test/one.plg'], docker: [], language: []}, {});
  h.ctx.installMulti(); h.accept(); h.finish();
  assert.match(h.alerts.at(-1).title, /Unable to verify/);
  assert.match(h.alerts.at(-1).text, /Install Logs/);
}
console.log('PASS: final verification, missing-app warning, skipped apps, and invalid response');

{
  const h = harness({plugin: [], docker: ['container'], language: []}, 'network');
  h.ctx.installMulti(); h.accept(); h.finish();
  assert.match(h.alerts.at(-1).title, /Unable to verify/);
  assert.match(h.alerts.at(-1).text, /Install Logs/);
}

const none = () => ({plugin: [], docker: [], language: []});
const url = 'https://example.test/one.plg';
const verifyRequests = h => h.requests.filter(r => r.action === 'verifyMultiInstall').map(r => JSON.parse(r.apps));
{
  const h = harness(none());
  h.ctx.actuallyInstallPlugin(url + '&deprecated&incompatible');
  assert.deepEqual(h.calls.find(c => c[0] === 'plugin'), ['plugin', 'plugin install https://proxy.test/' + url, 'verifyMultiInstall']);
  assert.ok(h.calls.includes('overrideConfirm'), 'single installs dismiss themselves');
  h.finish();
  assert.deepEqual(verifyRequests(h), [{docker: [], plugin: [url]}]);
  assert.ok(h.calls.includes('sidebarRefresh'));
  assert.equal(h.calls.includes('previousApps') || h.calls.includes('clear'), false);
}
{
  const h = harness(none(), undefined, [], {category: 'action_centre'});
  h.ctx.actuallyInstallPlugin(url); h.finish();
  assert.ok(h.calls.includes('actionCentre'));
}
{
  const h = harness(none());
  h.ctx.actuallyInstallPlugin('one.plg', true);
  assert.deepEqual(h.calls.find(c => c[0] === 'plugin'), ['plugin', 'plugin update one.plg', 'OpenSidebarAndRefreshDisplay']);
  assert.equal(h.calls.includes('overrideConfirm'), false);
}
for (const sidebar of ['/sidebar/path', '']) {
  for (const start of [h => h.ctx.actuallyInstallPlugin(url), h => h.ctx.reinstallDocker('container')]) {
    const h = harness(none(), {missing: ['app']}, [], {sidebar});
    start(h); h.finish();
    assert.equal(h.calls.includes('logs'), false, 'logs wait for the warning to be closed');
    h.accept();
    assert.deepEqual(h.calls.slice(sidebar ? -2 : -1), sidebar ? [['sidebar', sidebar], 'logs'] : ['logs']);
    assert.equal(h.calls.includes('sidebarRefresh'), false, 'a refresh would close the log dialog');
  }
}
{
  const h = harness(none());
  h.ctx.reinstallDocker('container');
  assert.equal(h.alerts.length, 0, 'no confirmation');
  assert.deepEqual(h.calls.find(c => c[0] === 'docker'), ['docker', 'update_container container ca_docker_run_override', 'installMultiPlugins']);
  h.finish();
  assert.deepEqual(verifyRequests(h), [{docker: ['container'], plugin: []}]);
  assert.ok(h.calls.includes('sidebarRefresh'));
}
{
  const h = harness(none(), undefined, [{name: 'container'}]);
  h.ctx.reinstallDocker('container'); h.accept();
  assert.match(h.alerts[0].text, /Click Edit/);
  assert.equal(h.calls.some(c => c[0] === 'docker') || h.calls.includes('closeSidebar'), false, 'a port conflict leaves the sidebar open');
}
for (const name of ['a b', 'a;b', 'a*b', '-a', 'a\n', '']) {
  const h = harness(none());
  h.ctx.reinstallDocker(name);
  assert.equal(h.calls.length, 0, 'invalid names never reach a command');
}
{
  const h = harness({plugin: [url], docker: ['container'], language: []});
  h.ctx.installMulti(); h.accept();
  h.ctx.actuallyInstallPlugin('https://example.test/two.plg');
  h.finish(0); h.finish(1); h.finish(2);
  assert.deepEqual(h.calls.filter(c => c[0] === 'plugin').map(c => c[1]),
    ['plugin install https://proxy.test/https://example.test/two.plg', 'multiplugin install ' + url + '*']);
  assert.deepEqual(verifyRequests(h), [{docker: [], plugin: ['https://example.test/two.plg']}, {docker: ['container'], plugin: [url]}]);
}
console.log('PASS: single plugin and container installs, failure logs, port conflicts, and overlapping installs');

{
  const h = harness(none(), undefined, [], {hold: true});
  h.ctx.reinstallDocker('container'); h.ctx.reinstallDocker('container');
  h.held.forEach(answer => answer());
  assert.equal(h.tasks.length, 1, 'a double click starts one task');
  h.ctx.reinstallDocker('container'); h.held[1]();
  assert.equal(h.tasks.length, 2, 'a later click works again');
}
{
  const h = harness(none(), undefined, [], {checkFails: true});
  h.ctx.reinstallDocker('container');
  assert.match(h.alerts[0].title, /Unable to verify port conflicts/);
  h.ctx.reinstallDocker('container');
  assert.equal(h.alerts.length, 2, 'a failed check does not block the next click');
  assert.equal(h.tasks.length, 0);
}
{
  const h = harness(none(), undefined, [], {existing: ['container']});
  h.ctx.reinstallDocker('container'); h.accept();
  assert.match(h.alerts[0].text, /already exists: container/);
  assert.equal(h.tasks.length, 0, 'an existing container is never replaced');
}
{
  const h = harness(none(), {missing: ['app']}, [], {sidebar: '/app/A'});
  h.ctx.actuallyInstallPlugin(url);
  h.ctx.sidebar = '/app/B';
  h.ctx.taskList = [{id: 'task1', plg: h.tasks[0][1]}];
  h.ctx.foregroundTask = id => h.calls.push(['task', id]);
  h.finish(); h.accept();
  assert.deepEqual(h.calls.slice(-2), [['sidebar', '/app/A'], ['task', 'task1']], 'a minimized failure shows its own app and output');
}
console.log('PASS: double clicks, existing containers, failed checks, and minimized failures');
