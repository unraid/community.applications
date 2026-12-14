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

function run(category, confirm = true, name = 'test') {
  const events = [];
  let complete;
  let delayed;
  let confirmOverridden = false;
  const context = {
    closeSidebar() {}, disableSearch() {}, enableSearch() {},
    setTimeout(callback, delay) { assert.equal(delay, 1000); delayed = callback; },
    swal(options, callback) { if (callback) callback(confirm); else events.push(['error']); },
    sprintf(text) { return text; }, myAlert() {}, myCloseAlert() {},
    caHtmlText(value) { return String(value ?? ""); },
    $(selector) {
      assert.equal(selector, '.selectedMenu');
      return {length: category === null ? 0 : 1, data: () => category};
    },
    overrideSweetAlertConfirm() { confirmOverridden = true; },
    post() { assert.fail('Uninstall must launch a Docker task instead of the legacy POST'); },
    ca_openDocker(command, title, plugin, callback) {
      assert.ok(confirmOverridden, "Restore the task dialog confirm behavior before opening");
      assert.equal(command, 'uninstallDocker.php '+name+' nchan');
      assert.equal(plugin, '');
      assert.equal(callback, 'postUninstallDocker');
      complete = () => context[callback]();
    },
    caRefreshInstalledMenuStates() { events.push(['counts']); },
    previousApps(...args) { events.push(['installed', ...args]); },
    refreshDisplay() { events.push(['refresh']); },
    actionCentre() { events.push(['action']); },
    appStore() { events.push(['home']); },
  };
  vm.runInNewContext(source, context);
  context.uninstallDocker(name, 'Displayed name');
  if (/[^a-zA-Z0-9_.-]/.test(name) || !/^[a-zA-Z0-9]/.test(name)) {
    assert.equal(complete, undefined);
    return events;
  }
  assert.deepEqual(events, [], 'Do not refresh before uninstall finishes');
  if (confirm) {
    assert.equal(complete, undefined, 'Wait before opening the uninstall task');
    assert.equal(typeof delayed, 'function');
    delayed();
    complete({status: 'Uninstalled'});
  }
  else assert.equal(complete, undefined, 'Cancel must not uninstall');
  return events;
}

for (const [category, filter] of [['installed_apps', ''], ['inst_docker', 'docker'], ['inst_plugins', 'plugins']]) {
  // Direct dispatch must work even if count refresh disables the last-container menu.
  assert.deepEqual(run(category), [['counts'], ['installed', true, false, filter]]);
}
assert.deepEqual(run('action_centre'), [['counts'], ['action']]);
assert.deepEqual(run('all_apps'), [['counts'], ['refresh']]);
assert.deepEqual(run(null), [['counts'], ['home']]);
assert.deepEqual(run('inst_docker', false), []);
assert.deepEqual(run('all_apps', true, 'custom-container_2.0'), [['counts'], ['refresh']]);
for (const name of ['bad;name', 'bad name', 'bad\n', '-bad']) {
  assert.deepEqual(run('all_apps', true, name), [['error']]);
}
console.log('Docker uninstall task and refresh tests passed');
