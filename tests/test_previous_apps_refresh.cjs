// Run with: node tests/test_previous_apps_refresh.cjs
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
  return match[0].replace(/<\?tr\(["']([^"']*)["']\);?\?>/g, '$1');
}

// Runs the real refresh chain. Requests wait in a queue until answered, as on the page.
function harness(selected, sorted = true) {
  const log = [], queue = [], timers = [];
  const state = {selected};
  let confirm;
  const $ = selector => {
    const category = (/data-category='([^']*)'/.exec(selector) || [])[1];
    const el = {
      length: 1,
      data: () => state.selected,
      attr: () => '', hasClass: name => name === 'enabledIcon' && sorted,
      each(fn) {if (selector === '.sortIcons') fn.call(selector); return el;},
      addClass(name) {if (name === 'selectedMenu') {state.selected = category; log.push('menu:' + category);} return el;},
      removeClass(name) {if (name === 'selectedMenu') state.selected = undefined; return el;},
      filter: () => category === 'previous_apps' || !category ? el : {length: 0},
      closest: () => el, show: () => el, prop: () => el,
    };
    return el;
  };
  const noop = () => {};
  const ctx = vm.createContext({
    $, caHasInstallLogs: true, data: {}, tr: text => text, sprintf: text => text, caHtmlText: text => text,
    post(options, callback) {queue.push({options, callback}); return {fail: noop};},
    postNoSpin: noop,
    swal(options, callback) {log.push('warning'); confirm = callback;},
    setTimeout(fn, ms) {timers.push({fn, ms});},
    updateDisplay() {log.push('list');}, caShowInstallLogs() {log.push('logs');},
  });
  for (const name of ['clearCategory', 'setPageOne', 'caLeaveDockerMode', 'clearSearchBox', 'showSortIcons', 'scrollToTop',
    'enableMultiInstall', 'clearMultiInstall', 'hideMultiInstall', 'getMaxPerPage', 'enableSearch', 'disableSearch',
    'closeSidebar', 'restoreSweetAlertConfirm', 'caRefreshInstalledMenuStates']) ctx[name] = noop;
  vm.runInContext(tasksSource, ctx);
  vm.runInContext('var caInstallBatch = {expected: {docker: [], plugin: []}};', ctx);
  const helpers = fs.readFileSync(path.join(__dirname, '../source/community.applications/usr/local/emhttp/plugins/community.applications/javascript/helpers.js'), 'utf8');
  vm.runInContext(/^function caNextListRequest\([^]*?^}/m.exec(helpers)[0], ctx);
  for (const name of ['changeSortOrder', 'previousApps', 'getPrevApps', 'verifyMultiInstall', 'caPreviousAppsSection', 'removeApp']) {
    vm.runInContext(source(name), ctx);
  }
  return {ctx, log, queue, timers, accept() {confirm(true);},
    answer(action, result = {}) {
      const request = queue.shift();
      assert.equal(request.options.action, action, `the next request is ${action}`);
      request.callback(result);
      return request.options;
    }};
}

for (const sorted of [true, false]) {
  const h = harness('prev_docker', sorted);
  h.ctx.verifyMultiInstall();
  h.answer('verifyMultiInstall', {missing: ['app']});
  h.accept();
  if (!sorted) h.answer('defaultSortOrder');
  assert.equal(h.answer('previous_apps').filter, 'docker', `the list of containers is requested, with the order ${sorted ? 'known' : 'unknown'}`);
  assert.deepEqual(h.timers, [], 'logs wait for the list');
  h.answer('display_content');
  assert.deepEqual(h.log, ['warning', 'list'], 'the list is drawn after the warning');
  assert.equal(h.timers.length, 1, 'one timer waits to open the logs');
  assert.ok(h.timers[0].ms >= 1000, 'the closing dialog gets time to finish');
  h.timers[0].fn();
  assert.deepEqual(h.log, ['warning', 'list', 'logs'], 'the logs open after the list');
}
{
  const h = harness('prev_plugins');
  h.ctx.verifyMultiInstall();
  h.answer('verifyMultiInstall', {missing: []});
  assert.equal(h.answer('previous_apps').filter, 'plugins', 'the list of plugins is requested');
  h.answer('display_content');
  assert.deepEqual(h.log, ['list'], 'a successful install only draws the list');
  assert.deepEqual(h.timers, [], 'success opens no logs');
}
console.log('PASS: failed multi-installs open the logs after the list is drawn');

for (const [selected, filter, menu] of [['prev_docker', 'docker', 'prev_docker'], ['prev_plugins', 'plugins', 'prev_plugins'],
  ['previous_apps', '', 'previous_apps'], ['installed_apps', '', 'previous_apps']]) {
  const h = harness(selected);
  h.ctx.removeApp('template.xml', 'app');
  h.accept();
  h.answer('remove_application');
  assert.equal(h.answer('previous_apps').filter, filter, `removing an app from ${selected} requests the same list again`);
  assert.ok(h.log.includes('menu:' + menu), 'the menu matches the list');
}
console.log('PASS: removing one app keeps the menu and list on the same section');
