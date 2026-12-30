// Run with: node tests/test_multi_install_handoff.cjs
const { assert } = require('./chatty.cjs');
const { tasksSource } = require('./load_tasks.cjs');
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
function harness(selected, verification = {missing: []}, conflicts = [], {category = '', sidebar = '/sidebar/path', existing = [], hold = false, checkFails = false, feedPending = false, installLogs = true, networks = [], createResult = () => ({status: 'ok'}), order} = {}) {
  const calls = [], tasks = [], held = [];
  const answers = networks.slice();
  let confirm;
  const alerts = [];
  const requests = [];
  const $ = () => ({css() {return this;}, data() {return category;}, filter() {return this;}, show() {return this;}, text(value) {return {html() {return value;}};}});
  $.each = (items, fn) => items.forEach((item, i) => fn(i, item));
  const ctx = vm.createContext({
    $, caHasInstallLogs: installLogs, ca_done_override: false,
    getSelectedApps: () => selected,
    cookiesEnabled: () => true, caSessSet() {}, caSessGet(key) {return key === 'sidebarAppPath' ? sidebar : 'App';}, stripTags: text => text, data: {},
    closeSidebar() {calls.push('closeSidebar');}, OpenSidebarAndRefreshDisplay() {calls.push('sidebarRefresh');},
    showSidebarApp(path, name, onShown) {calls.push(['sidebar', path]); onShown();}, caShowInstallLogs() {calls.push('logs');}, caSessRemove() {}, saveState() {},
    installSort: () => 0,
    disableSearch() {}, enableSearch() {}, myCloseAlert() {}, clearMultiInstall() {calls.push('clear');},
    restoreSweetAlertConfirm() {}, caRefreshInstalledMenuStates() {calls.push('menuStates');},
    overrideSweetAlertConfirm() {calls.push('overrideConfirm');},
    hidePluginPending(url) {calls.push(['hide', url]);},
    refreshDisplay() {calls.push('refresh');}, previousApps(installed, dontClear, filter, callback) {calls.push('previousApps'); ctx.listed = {installed, filter, callback};}, actionCentre() {calls.push('actionCentre');},
    tr: text => text, sprintf: (text, ...values) => text.replace(/%s/g, () => values.shift()),
    makePlural: text => text,
    swal(options, callback) {alerts.push(options); confirm = callback;},
    setTimeout(fn) {fn();},
    post(options, callback) {
      calls.push(['post', options.action]);
      requests.push(options);
      if (options.action === 'checkMultiPortConflicts' && checkFails) return {fail(fn) {fn();}};
      if (options.action === 'checkMultiPortConflicts' && hold) {held.push(() => callback({conflicts, existing})); return {fail() {}};}
      if (options.action === 'createDockerNetwork') {
        const created = createResult(options.network);
        if (created) callback(created);
        return {fail(fn) {if (!created) fn();}};
      }
      if (options.action === 'checkMultiPortConflicts' && answers.length) {callback({conflicts: [], existing: [], networks: answers.shift(), order}); return {fail() {}};}
      if (verification !== 'network' || options.action !== 'verifyMultiInstall') callback(options.action === 'checkMultiPortConflicts' ? feedPending ? {feedPending} : {conflicts, existing, order} : options.action === 'verifyMultiInstall' ? verification : {saved: true});
      return {fail(fn) {if (verification === 'network' && options.action === 'verifyMultiInstall') fn();}};
    },
    ca_openDocker(command, title, plugin, callback) {tasks.push([callback, plugin]); calls.push(['docker', command, callback]);},
    ca_openPlugin(command, title, plugin, callback) {tasks.push([callback, plugin]); calls.push(['plugin', command, callback]);},
  });
  vm.runInContext("String.prototype.basename = function() { return this.split('/').pop(); };", ctx);
  vm.runInContext(tasksSource, ctx);
  vm.runInContext('var caInstallBatch = null; var caReinstallChecking = false; var caFeedRetrying = false; var caFeedFailed = false;', ctx);
  ctx.window = ctx;
  $.trim = text => (text || '').trim();
  ctx.caHydrateFullFeed = () => {requests.push({action: 'hydrateFullFeed'}); return {always() {}};};
  for (const name of ['installMulti', 'caShowFeedPending', 'caStartInstallBatch', 'installMultiPlugins', 'verifyMultiInstall', 'caPreviousAppsSection',
    'deleteMulti', 'actuallyInstallPlugin', 'reinstallDocker', 'caInstallFailed']) {
    vm.runInContext(source(name), ctx);
  }
  // finish(n) runs the completion callback of the nth started task, as the webGUI does.
  const finish = (n = tasks.length - 1) => ctx[tasks[n][0]](tasks[n][1]);
  return {ctx, calls, alerts, requests, tasks, held, finish, accept() {assert.ok(confirm, 'a dialog is waiting for the user to agree'); confirm(true);}, decline() {assert.ok(confirm, 'a dialog is waiting for the user to decline'); confirm(false);}};
}

{
  const h = harness({plugin: ['https://example.test/one.plg'], docker: ['container'], language: []});
  h.ctx.installMulti(); h.accept();
  assert.equal(h.calls.find(c => Array.isArray(c) && c[0] === 'docker')[2], 'installMultiPlugins', 'the plugins are installed after the containers');
  assert.equal(h.calls.some(c => Array.isArray(c) && c[0] === 'plugin'), false, 'no plugin is started while the containers install');
  h.finish();
  assert.deepEqual(h.calls.filter(c => Array.isArray(c) && c[0] === 'post').map(c => c[1]),
    ['checkMultiPortConflicts', 'saveMultiPluginPending'], 'ports are checked first, and the plugins are saved before they start');
  assert.deepEqual(h.calls.find(c => Array.isArray(c) && c[0] === 'plugin'),
    ['plugin', 'multiplugin install https://example.test/one.plg*', 'verifyMultiInstall'], 'the plugins start as one task that is verified at the end');
}
{
  const h = harness({plugin: [], docker: ['container'], language: []});
  h.ctx.installMulti(); h.accept(); h.finish();
  assert.ok(h.calls.includes('previousApps'), 'Docker-only install returns to Previous Apps without empty plugin install');
  assert.equal(h.calls.some(c => Array.isArray(c) && c[0] === 'plugin'), false, 'no plugin task starts when only containers were selected');
}
{
  const h = harness({plugin: ['https://example.test/one.plg'], docker: [], language: []});
  h.ctx.installMulti(); h.accept();
  assert.equal(h.calls.some(c => Array.isArray(c) && c[0] === 'docker'), false, 'no container task starts when only plugins were selected');
  assert.deepEqual(h.calls.find(c => Array.isArray(c) && c[0] === 'plugin'),
    ['plugin', 'multiplugin install https://example.test/one.plg*', 'verifyMultiInstall'], 'the plugins start at once when there are no containers');
}
console.log('PASS: Docker and plugin bulk install handoffs without reload');

{
  const h = harness({plugin: ['https://example.test/one.plg'], docker: ['container'], language: []}, {missing: ['container', '<test>.plg']});
  h.ctx.installMulti(); h.accept(); h.finish();
  assert.equal(h.requests.some(r => r.action === 'verifyMultiInstall'), false, 'wait for plugins');
  h.finish();
  const request = h.requests.find(r => r.action === 'verifyMultiInstall');
  assert.deepEqual(JSON.parse(request.apps), {docker: ['container'], plugin: ['https://example.test/one.plg']}, 'the check at the end asks about every selected app');
  const alert = h.alerts.at(-1);
  assert.match(alert.text, /container\n<test>\.plg/, 'the warning names both missing apps');
  assert.match(alert.text, /Install Logs/, 'the warning points to the Install Logs');
  assert.equal(alert.html, false, 'the names of missing apps are shown as text, not as HTML');
  assert.equal(h.calls.includes('previousApps'), false, 'refresh cannot dismiss warning');
  h.accept();
  assert.ok(h.calls.includes('previousApps'), 'the list is shown after the warning is closed');
  h.finish();
  assert.equal(h.requests.filter(r => r.action === 'verifyMultiInstall').length, 1, 'the installation is verified only once');
}
{
  const h = harness({plugin: [], docker: ['skip', 'install'], language: []}, {missing: []}, [{name: 'skip'}]);
  h.ctx.installMulti(); h.accept(); h.accept(); h.finish();
  assert.deepEqual(JSON.parse(h.requests.find(r => r.action === 'verifyMultiInstall').apps).docker, ['install'], 'a container skipped for its port is not verified');
  assert.ok(h.calls.includes('previousApps'), 'the list is shown after the installation');
}
{
  const h = harness({plugin: ['https://example.test/one.plg'], docker: [], language: []}, {});
  h.ctx.installMulti(); h.accept(); h.finish();
  assert.match(h.alerts.at(-1).title, /Unable to verify/, 'an answer without a result says the installs could not be verified');
  assert.match(h.alerts.at(-1).text, /Install Logs/, 'that warning points to the Install Logs');
}
for (const [verification, expected] of [
  [{missing: ['container']}, /^container did not install\./],
  [{missing: ['one.plg']}, /^one did not install\./],
  [{missing: ['container', 'one.plg']}, /^These applications did not install:\ncontainer\none\n\n/],
  [{missing: ['worker.plg']}, /^worker\.plg did not install\./],
  [{}, /^Check Installed Apps/],
  ['network', /^Check Installed Apps/],
]) {
  const h = harness({plugin: [], docker: ['container', 'worker.plg'], language: []}, verification, [], {installLogs: false});
  h.ctx.installMulti(); h.accept(); h.finish();
  assert.doesNotMatch(h.alerts.at(-1).text, /Logs/, 'before 7.4 the warning does not mention the logs');
  assert.match(h.alerts.at(-1).text, expected, 'before 7.4 the warning names what failed');
}
console.log('PASS: final verification, missing-app warning, skipped apps, and invalid response');

{
  const h = harness({plugin: [], docker: ['container'], language: []}, 'network');
  h.ctx.installMulti(); h.accept(); h.finish();
  assert.match(h.alerts.at(-1).title, /Unable to verify/, 'a failed request says the installs could not be verified');
  assert.match(h.alerts.at(-1).text, /Install Logs/, 'that warning also points to the Install Logs');
}

const none = () => ({plugin: [], docker: [], language: []});
const url = 'https://example.test/one.plg';
const verifyRequests = h => h.requests.filter(r => r.action === 'verifyMultiInstall').map(r => JSON.parse(r.apps));
{
  const h = harness(none());
  h.ctx.actuallyInstallPlugin(url + '&deprecated&incompatible');
  assert.deepEqual(h.calls.find(c => c[0] === 'plugin'), ['plugin', 'plugin install https://proxy.test/' + url, 'verifyMultiInstall'], 'the plugin installs through the proxy and without the extra marks on its address');
  assert.ok(h.calls.includes('overrideConfirm'), 'single installs dismiss themselves');
  h.finish();
  assert.deepEqual(verifyRequests(h), [{docker: [], plugin: [url]}], 'the single plugin is verified by its plain address');
  assert.ok(h.calls.includes('sidebarRefresh'), 'the open sidebar is refreshed after a single plugin');
  assert.equal(h.calls.includes('previousApps') || h.calls.includes('clear'), false, 'a single install neither opens Previous Apps nor clears the selection');
}
{
  const h = harness(none(), undefined, [], {category: 'action_centre'});
  h.ctx.actuallyInstallPlugin(url); h.finish();
  assert.ok(h.calls.includes('actionCentre'), 'an install from the Action Center goes back there');
}
{
  const h = harness(none());
  h.ctx.actuallyInstallPlugin('one.plg', true);
  assert.deepEqual(h.calls.find(c => c[0] === 'plugin'), ['plugin', 'plugin update one.plg', 'OpenSidebarAndRefreshDisplay'], 'an update runs as an update and refreshes the sidebar');
  assert.ok(h.calls.indexOf('overrideConfirm') >= 0 && h.calls.indexOf('overrideConfirm') < h.calls.findIndex(c => c[0] === 'plugin'),
    'single updates dismiss themselves');
}
for (const sidebar of ['/sidebar/path', '']) {
  for (const start of [h => h.ctx.actuallyInstallPlugin(url), h => h.ctx.reinstallDocker('container')]) {
    const h = harness(none(), {missing: ['app']}, [], {sidebar});
    start(h); h.finish();
    assert.equal(h.calls.includes('logs'), false, 'logs wait for the warning to be closed');
    h.accept();
    assert.deepEqual(h.calls.slice(sidebar ? -2 : -1), sidebar ? [['sidebar', sidebar], 'logs'] : ['logs'], 'closing the warning opens the logs, over the sidebar if one was open');
    assert.equal(h.calls.includes('sidebarRefresh'), false, 'a refresh would close the log dialog');
  }
}
{
  const h = harness(none());
  h.ctx.reinstallDocker('container');
  assert.equal(h.alerts.length, 1, 'no confirmation');
  assert.equal(h.alerts[0].showConfirmButton, false, 'the port check blocks the page');
  assert.equal(h.alerts[0].allowOutsideClick, false, 'the port check cannot be clicked away');
  assert.deepEqual(h.calls.find(c => c[0] === 'docker'), ['docker', 'update_container container ca_docker_run_override', 'installMultiPlugins'], 'the container starts as one task');
  h.finish();
  assert.deepEqual(verifyRequests(h), [{docker: ['container'], plugin: []}], 'the single container is verified by its name');
  assert.ok(h.calls.includes('sidebarRefresh'), 'the open sidebar is refreshed after a single container');
}
{
  const h = harness(none(), undefined, [{name: 'container'}]);
  h.ctx.reinstallDocker('container'); h.accept();
  assert.match(h.alerts.at(-1).text, /Click Edit/, 'a port conflict tells the user to click Edit');
  assert.equal(h.calls.some(c => c[0] === 'docker') || h.calls.includes('closeSidebar'), false, 'a port conflict leaves the sidebar open');
}
for (const name of ['a b', 'a;b', 'a*b', '-a', 'a\n', '']) {
  const h = harness(none());
  h.ctx.reinstallDocker(name);
  assert.equal(h.calls.length, 0, 'invalid names never reach a command');
}
console.log('PASS: single plugin and container installs, failure logs, and port conflicts');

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
  assert.match(h.alerts.at(-1).title, /Unable to verify port conflicts/, 'a failed port check says so');
  h.ctx.reinstallDocker('container');
  assert.equal(h.alerts.length, 4, 'a failed check does not block the next click');
  assert.equal(h.tasks.length, 0, 'nothing is installed when the port check failed');
}
{
  const h = harness(none(), undefined, [], {existing: ['container']});
  h.ctx.reinstallDocker('container'); h.accept();
  assert.match(h.alerts.at(-1).text, /already exists: container/, 'the user is told the container already exists');
  assert.equal(h.tasks.length, 0, 'an existing container is never replaced');
}
{
  const h = harness(none(), undefined, [], {feedPending: true});
  h.ctx.reinstallDocker('container'); h.accept();
  assert.match(h.alerts.at(-1).title, /Unavailable until feed downloads/, 'the user is told to wait for the feed');
  h.ctx.reinstallDocker('container');
  assert.equal(h.alerts.length, 4, 'waiting for the feed does not block the next click');
  assert.equal(h.tasks.length, 0, 'nothing is installed before the feed has arrived');
  assert.equal(h.requests.filter(r => r.action === 'hydrateFullFeed').length, 1, 'repeated clicks ask for the feed once');
}
console.log('PASS: double clicks, existing containers, and failed checks');

{
  const net = (network, create, ...apps) => ({network, create, apps});
  const batch = () => ({plugin: [], docker: ['one', 'two', 'three'], language: []});
  const checks = h => h.requests.filter(r => r.action === 'checkMultiPortConflicts').map(r => JSON.parse(r.templates));
  const created = h => h.requests.filter(r => r.action === 'createDockerNetwork').map(r => r.network);
  const installs = h => h.calls.filter(c => c[0] === 'docker').map(c => c[1]);
  const start = options => {
    const h = harness(batch(), undefined, options.conflicts, options);
    h.ctx.installMulti(); h.accept();
    return h;
  };
  const missing = [net('front', true, 'one'), net('back', true, 'one', 'two')];

  let h = start({networks: [missing]});
  assert.match(h.alerts.at(-1).text, /<tr><td>front<\/td><td>one<\/td><\/tr><tr><td>back<\/td><td>one<br>two<\/td><\/tr><\/tbody><\/table>$/, 'the dialog lists each missing network with its apps');
  assert.deepEqual([created(h), installs(h)], [[], []], 'nothing happens before the answer');
  h.accept();
  assert.deepEqual(created(h), ['front', 'back'], 'agreeing creates both networks');
  assert.deepEqual(checks(h), [batch().docker, batch().docker], 'ports are checked again with the networks in place');
  assert.deepEqual(installs(h), ['update_container one*two*three ca_docker_run_override'], 'all three containers are installed once the networks exist');

  h = start({networks: [missing], conflicts: [{name: 'two'}]});
  h.accept();
  assert.equal(h.alerts.at(-1).title, 'Port Conflicts', 'a port conflict found after creating the networks is shown');
  h.accept();
  assert.deepEqual(installs(h), ['update_container one*three ca_docker_run_override'], 'the container with the port conflict is left out');

  h = start({networks: [missing]});
  h.decline();
  assert.deepEqual(created(h), [], 'declining creates no network');
  assert.deepEqual(checks(h).at(-1), ['three'], 'declining checks the ports of the remaining container only');
  assert.deepEqual(installs(h), ['update_container three ca_docker_run_override'], 'apps without their network are skipped');

  h = start({networks: [[net('br5', false, 'one'), net('back', true, 'one', 'two')], [net('back', true, 'two')]]});
  assert.match(h.alerts.at(-1).text, /skipped because their network is not available.*<tr><td>br5<\/td><td>one<\/td><\/tr><\/tbody><\/table>$/, 'the dialog lists the network that cannot be created and its app');
  assert.ok(!h.alerts.at(-1).showCancelButton, 'there is nothing to decline when the network cannot be created');
  h.accept();
  assert.deepEqual(checks(h).at(-1), ['two', 'three'], 'the next check leaves out the app on that network');
  h.accept();
  assert.deepEqual(created(h), ['back'], 'the network that can be created is created');
  assert.deepEqual(installs(h), ['update_container two*three ca_docker_run_override'], 'the two containers with a usable network are installed');

  for (const [result, text] of [[{error: 'no subnet'}, /^no subnet/], [null, /^The network could not be created\./]]) {
    h = start({networks: [missing, [net('back', true, 'two')]], createResult: name => name === 'front' ? result : {status: 'ok'}});
    h.accept();
    assert.equal(h.alerts.at(-1).title, 'Network not created', 'the dialog says the network was not created');
    assert.match(h.alerts.at(-1).text, text, 'the dialog says why the network was not created');
    h.accept();
    assert.deepEqual([created(h), installs(h)], [['front'], []], 'the other network still waits for an answer');
    assert.equal(h.alerts.at(-1).title, 'Create missing networks?', 'the user is asked about the remaining network');
    h.accept();
    assert.deepEqual(created(h), ['front', 'back'], 'agreeing creates the remaining network');
    assert.deepEqual(installs(h), ['update_container two*three ca_docker_run_override'], 'a failure only skips the apps on that network');
  }

  h = start({order: ['three', 'one', 'two'], conflicts: [{name: 'one'}]});
  h.accept();
  assert.deepEqual(installs(h), ['update_container three*two ca_docker_run_override'], 'the server decides the order');

  h = start({networks: [missing], order: ['three', 'two', 'one']});
  h.accept();
  assert.deepEqual(installs(h), ['update_container three*two*one ca_docker_run_override'], 'the order is kept after networks are created');

  h = start({conflicts: [{name: 'one'}, {name: 'two', container: 'one'}]});
  assert.match(h.alerts.at(-1).text, /<strong>one<\/strong><br><strong>two<\/strong> \(container:one\)$/, 'a conflict with another app names that app');

  for (const create of [true, false]) {
    h = harness(none(), undefined, [], {networks: [[net('front', create, 'container')]]});
    h.ctx.reinstallDocker('container');
    if (create) h.decline(); else h.accept();
    assert.deepEqual([checks(h).length, installs(h), h.calls.includes('closeSidebar')], [1, [], false], 'a single install stops and leaves the sidebar open');
  }
  h = harness(none(), undefined, [], {networks: [[net('front', true, 'container')]]});
  h.ctx.reinstallDocker('container'); h.accept();
  assert.deepEqual([created(h), installs(h)], [['front'], ['update_container container ca_docker_run_override']], 'a single install creates its network and then starts');
}
console.log('PASS: missing networks are created, skipped, or stop the installation');

for (const [category, section] of [['prev_docker', 'docker'], ['prev_plugins', 'plugins'], ['previous_apps', '']]) {
  const selected = {plugin: ['https://example.test/one.plg'], docker: [], language: [], deletePaths: ['one']};
  const installed = harness(selected, undefined, [], {category});
  installed.ctx.installMulti(); installed.accept(); installed.finish();
  assert.equal(installed.ctx.listed.installed, false, `${category}: the list shows apps that are not installed`);
  assert.equal(installed.ctx.listed.filter, section, 'a bulk install stays on the open section');
  assert.ok(installed.calls.includes('menuStates'), 'a bulk install updates the disabled submenu items');
  assert.equal(installed.ctx.listed.callback, undefined, 'a successful install does not open the logs');

  const failed = harness(selected, {missing: ['one.plg']}, [], {category});
  failed.ctx.installMulti(); failed.accept(); failed.finish(); failed.accept();
  assert.equal(failed.ctx.listed.filter, section, `${category}: a failed install stays on the open section`);
  assert.equal(failed.calls.includes('logs'), false, 'logs wait for the list, which closes dialogs');
  failed.ctx.listed.callback();
  assert.equal(failed.calls.at(-1), 'logs', `${category}: a failed install opens the logs after the list`);

  const removed = harness(selected, undefined, [], {category});
  removed.ctx.mySpinner = () => {};
  removed.ctx.deleteMulti(); removed.accept();
  assert.equal(removed.ctx.listed.filter, section, 'a bulk remove stays on the open section');
  assert.ok(removed.calls.includes('menuStates'), 'a bulk remove updates the disabled submenu items');
}
console.log('PASS: Previous Apps section is kept and bulk failures open the logs after the list');
