// Run with: node tests/test_multi_update_handoff.cjs
const { assert } = require('./chatty.cjs');
const { tasksSource } = require('./load_tasks.cjs');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const page = fs.readFileSync(path.join(__dirname,
  '../source/community.applications/usr/local/emhttp/plugins/community.applications/Apps.page'), 'utf8');
const start = page.indexOf('function updateMulti()');
const end = page.indexOf('\nfunction installMulti()', start);
assert.ok(start >= 0 && end > start, 'the update functions are found in Apps.page');
const source = tasksSource + page.slice(start, end).replace(/<\?[\s\S]*?\?>/g, 'translated');

function run(selection, confirm = true) {
  const events = [];
  const timers = [];
  let dialogText;
  let currentSelection = selection;
  let currentConfirm = confirm;
  const installState = {plugin: 'existing install', pluginCount: 1, pluginArray: ['existing']};
  const context = {
    caMultiPluginUpdate: {plugin: 'stale update', pluginCount: 9, pluginArray: ['stale']},
    caMultiPluginInstall: installState,
    getSelectedApps: () => currentSelection,
    $: {each: (items, fn) => items.forEach((item, index) => fn(index, item)), trim: text => String(text).trim()},
    swal(options, callback) { dialogText = options.text; callback(currentConfirm); },
    sprintf: (_, count) => String(count),
    tr: text => text,
    makePlural: (_, count) => String(count),
    myCloseAlert() { events.push('close'); },
    overrideSweetAlertConfirm() { events.push('override'); },
    ca_openDocker(command, title, unused, callback) { events.push(['docker', command, callback]); },
    ca_openPlugin(command) { events.push(['plugin', command]); },
    actionCentre() { events.push('actionCentre'); },
    enableSearch() { events.push('enableSearch'); },
    setTimeout(fn) { timers.push(fn); },
  };
  vm.runInNewContext(source, context);
  context.updateMulti();
  const flush = () => { while (timers.length) timers.shift()(); };
  flush();
  return {
    context, events, dialogText, installState, flush,
    setSelection(next) { currentSelection = next; },
    setConfirm(next) { currentConfirm = next; },
  };
}

const plugin = {basename: () => 'sample.plg', toString: () => '/tmp/sample.plg'};
const pluginOnly = run({plugin: [plugin], docker: [], language: []});
assert.equal(pluginOnly.dialogText, '1', 'one plugin counts as one app');
assert.deepEqual(pluginOnly.events, ['close', 'override', ['plugin', 'multiplugin update /tmp/sample.plg*'], 'enableSearch'], 'one plugin is updated without a container task');
assert.equal(pluginOnly.context.caMultiPluginInstall, pluginOnly.installState, 'an update leaves the install batch alone');
assert.equal(pluginOnly.installState.plugin, 'existing install', 'the waiting install keeps its plugins');

const mixed = run({plugin: [plugin], docker: ['container'], language: []});
assert.equal(mixed.dialogText, '2', 'a plugin and a container count as two apps');
assert.deepEqual(mixed.events, ['close', 'override', ['docker', 'update_container container', 'multiUpdatePlugins']], 'the containers are updated first, and the plugins wait');
mixed.context.multiUpdatePlugins();
mixed.flush();
assert.deepEqual(mixed.events.slice(-3), ['override', ['plugin', 'multiplugin update /tmp/sample.plg*'], 'enableSearch'], 'the plugins are updated after the containers');

const otherPlugin = {basename: () => 'other.plg', toString: () => '/tmp/other.plg'};
const overlapping = run({plugin: [plugin], docker: ['container'], language: []});
overlapping.setSelection({plugin: [otherPlugin], docker: [], language: []});
overlapping.setConfirm(false);
overlapping.context.updateMulti();
overlapping.context.multiUpdatePlugins();
overlapping.flush();
assert.deepEqual(overlapping.events.slice(-3),
  ['override', ['plugin', 'multiplugin update /tmp/sample.plg*'], 'enableSearch'], 'a second, cancelled update does not change the running one');

const dockerOnly = run({plugin: [], docker: ['container'], language: []});
dockerOnly.context.multiUpdatePlugins();
assert.equal(dockerOnly.events.at(-1), 'actionCentre', 'the Action Center is shown when there are no plugins to update');

const languageOnly = run({plugin: [], docker: [], language: ['language.plg']});
assert.equal(languageOnly.dialogText, '1', 'one language counts as one app');
assert.deepEqual(languageOnly.events.slice(-3),
  ['override', ['plugin', 'multiplugin update language.plg*'], 'enableSearch'], 'a language is updated like a plugin');

const cancelled = run({plugin: [plugin], docker: [], language: []}, false);
assert.deepEqual(cancelled.events, ['enableSearch'], 'cancelling updates nothing');

console.log('Bulk update handoff tests passed');
