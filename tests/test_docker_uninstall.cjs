// Run with: node tests/test_docker_uninstall.cjs
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const page = fs.readFileSync(path.join(__dirname, '../source/community.applications/usr/local/emhttp/plugins/community.applications/Apps.page'), 'utf8');
const start = page.indexOf('function uninstallDocker(');
const end = page.indexOf('\nfunction appStore(', start);
assert.ok(start >= 0 && end > start);
const source = page.slice(start, end).replace(/<\?[\s\S]*?\?>/g, 'translation');

function run(category, confirm = true) {
  const events = [];
  let complete;
  let portsComplete;
  const context = {
    closeSidebar() {}, disableSearch() {}, enableSearch() {},
    swal(options, callback) { callback(confirm); },
    sprintf(text) { return text; }, myAlert() {}, myCloseAlert() {},
    $(selector) {
      assert.equal(selector, '.selectedMenu');
      return {length: category === null ? 0 : 1, data: () => category, trigger: () => events.push(["click"])};
    },
    post(request, callback) {
      if (request.action === 'uninstall_docker') complete = callback;
      else { assert.equal(request.action, 'getPortsInUse'); portsComplete = callback; }
    },
    caRefreshInstalledMenuStates() { events.push(['counts']); },
    previousApps(...args) { events.push(['installed', ...args]); },
    refreshDisplay() { events.push(['refresh']); },
    actionCentre() { events.push(['action']); },
    appStore() { events.push(['home']); },
  };
  vm.runInNewContext(source, context);
  context.uninstallDocker('/boot/config/plugins/dockerMan/templates-user/my-test.xml', 'test');
  assert.deepEqual(events, [], 'Do not refresh before uninstall finishes');
  if (confirm) {
    complete({status: 'Uninstalled'});
    assert.deepEqual(events, [], 'Wait for port refresh before rebuilding the list');
    portsComplete({portsInUse: ['8080']});
    assert.deepEqual(context.portsInUse, ['8080']);
  }
  else assert.equal(complete, undefined, 'Cancel must not uninstall');
  return events;
}

for (const [category, filter] of [['installed_apps', ''], ['inst_docker', 'docker'], ['inst_plugins', 'plugins']]) {
  // Direct dispatch must work even if the selected last-container menu is disabled.
  assert.deepEqual(run(category), [['installed', true, false, filter]]);
}
assert.deepEqual(run('action_centre'), [['action']]);
assert.deepEqual(run('all_apps'), [['click']]);
assert.deepEqual(run(null), [['click']]);
assert.deepEqual(run('inst_docker', false), []);
console.log('Docker uninstall refresh tests passed');
