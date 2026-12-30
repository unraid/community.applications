// Run with: node tests/test_docker_uninstall.cjs
const { assert } = require('./chatty.cjs');
const { tasksSource } = require('./load_tasks.cjs');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const page = fs.readFileSync(path.join(__dirname, '../source/community.applications/usr/local/emhttp/plugins/community.applications/Apps.page'), 'utf8');
const start = page.indexOf('function uninstallDocker(');
const end = page.indexOf('\nfunction appStore(', start);
assert.ok(start >= 0 && end > start, 'the uninstall function is found in Apps.page');
const source = tasksSource + page.slice(start, end).replace(/<\?[\s\S]*?\?>/g, 'translation');

function run(category, confirm = true, name = 'test') {
  const events = [];
  let complete;
  let delayed;
  let confirmOverridden = false;
  let dropped = null;
  const context = {
    closeSidebar() {}, disableSearch() {}, enableSearch() {},
    caDropUninstallSelection(type, names) { dropped = [type, names.join()]; },
    setTimeout(callback, delay) { assert.equal(delay, 1000, 'the uninstall task waits one second for the dialog to close'); delayed = callback; },
    swal(options, callback) { if (callback) callback(confirm); else events.push(['error']); },
    sprintf: (text, value) => text.replace('%s', value), tr: text => text, makePlural: text => text, myAlert() {}, myCloseAlert() {},
    caHtmlText(value) { return String(value ?? ""); },
    $: Object.assign(selector => {
      assert.equal(selector, '.selectedMenu', 'the open section is read from the selected menu item');
      return {length: category === null ? 0 : 1, data: () => category};
    }, {trim: text => String(text).trim()}),
    overrideSweetAlertConfirm() { confirmOverridden = true; },
    post() { assert.fail('Uninstall must launch a Docker task instead of the legacy POST'); },
    ca_openDocker(command, title, plugin, callback) {
      assert.equal(title, 'translation', 'the title is the old one before Unraid 7.4');
      assert.ok(confirmOverridden, "Restore the task dialog confirm behavior before opening");
      assert.equal(command, 'uninstallDocker.php '+name+' nchan', 'the task runs the uninstall script for this container');
      assert.equal(plugin, '', 'no plugin name is passed for a container');
      assert.equal(callback, 'postUninstallDocker', 'the page is refreshed through postUninstallDocker when the task ends');
      complete = () => context[callback]();
    },
    setupActionCentre() { events.push(['menu']); },
    caRefreshInstalledMenuStates() { events.push(['counts']); },
    previousApps(...args) { events.push(['installed', ...args]); },
    refreshDisplay() { events.push(['refresh']); },
    actionCentre() { events.push(['action']); },
    appStore() { events.push(['home']); },
  };
  vm.runInNewContext(source, context);
  context.uninstallDocker(name, 'Displayed name');
  if (/[^a-zA-Z0-9_.-]/.test(name) || !/^[a-zA-Z0-9]/.test(name)) {
    assert.equal(complete, undefined, `the unsafe name ${JSON.stringify(name)} never starts a task`);
    assert.equal(dropped, null, 'an app that cannot be uninstalled stays selected');
    return events;
  }
  assert.deepEqual(events, [], 'Do not refresh before uninstall finishes');
  assert.deepEqual(dropped, confirm ? ['docker', name] : null, confirm ? 'only this container leaves the bulk selection' : 'cancelling keeps the bulk selection');
  if (confirm) {
    assert.equal(complete, undefined, 'Wait before opening the uninstall task');
    assert.equal(typeof delayed, 'function', 'the uninstall task is scheduled after confirming');
    delayed();
    complete({status: 'Uninstalled'});
  }
  else assert.equal(complete, undefined, 'Cancel must not uninstall');
  return events;
}

for (const [category, filter] of [['installed_apps', ''], ['inst_docker', 'docker'], ['inst_plugins', 'plugins']]) {
  // Direct dispatch must work even if count refresh disables the last-container menu.
  assert.deepEqual(run(category), [['menu'], ['counts'], ['installed', true, true, filter]], `uninstalling from ${category} updates the counts and shows that list again, with the other apps still selected`);
}
assert.deepEqual(run('action_centre'), [['menu'], ['counts'], ['action']], 'uninstalling from the Action Center goes back to the Action Center');
assert.deepEqual(run('all_apps'), [['menu'], ['counts'], ['refresh']], 'uninstalling from All Apps refreshes the cards');
assert.deepEqual(run(null), [['menu'], ['counts'], ['home']], 'uninstalling without a selected menu item goes Home');
assert.deepEqual(run('inst_docker', false), [], 'cancelling refreshes nothing');
assert.deepEqual(run('all_apps', true, 'custom-container_2.0'), [['menu'], ['counts'], ['refresh']], 'a name with dots, dashes and underscores is accepted');
for (const name of ['bad;name', 'bad name', 'bad\n', '-bad']) {
  assert.deepEqual(run('all_apps', true, name), [['error']], `the unsafe name ${JSON.stringify(name)} shows an error`);
}
// Unraid skips a script or plugin hook without the executable bit, and an uninstall then ends in "error" with no output.
// Read the mode git recorded: with core.fileMode off, the file on disk can be executable while the commit is not.
const { execFileSync } = require('node:child_process');
const plugin = path.join(__dirname, '../source/community.applications/usr/local/emhttp/plugins/community.applications');
const committed = execFileSync('git', ['ls-files', '-s', '--', 'scripts', 'pluginPreAndPostScripts'], {cwd: plugin, encoding: 'utf8'}).trim().split('\n');
assert.ok(committed.some(line => line.endsWith('\tscripts/uninstallDocker.php')), 'git lists the uninstall script');
for (const line of committed) {
  const [info, name] = line.split('\t');
  assert.equal(info.split(' ')[0], '100755', `${name} is executable in git (fix: git update-index --chmod=+x)`);
}
console.log('Docker uninstall task and refresh tests passed');
