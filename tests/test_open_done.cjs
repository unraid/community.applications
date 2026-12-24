// Run with: node tests/test_open_done.cjs
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const page = fs.readFileSync(path.join(__dirname, '../source/community.applications/usr/local/emhttp/plugins/community.applications/Apps.page'), 'utf8');
const start = page.indexOf('const originalOpenDone = openDone;');
const end = page.indexOf('function ca_openPlugin(', start);
function setup() {
  const events = [];
  const timers = [];
  const ui = {dialog: {}, visible: true, cleared: 0};
  const context = {
    ca_done_override: false,
    document: {getElementById(id) { assert.equal(id, 'swaltext'); return ui.dialog; }},
    openDone(data) { events.push(['original', data]); return data === '_DONE_'; },
    $(selector) {
      if (selector === '.sweet-alert') return {is: () => ui.visible};
      if (selector === 'body') return {removeClass(name) { assert.equal(name, 'ca_done_override'); ui.cleared++; }};
      assert.equal(selector, 'button.confirm');
      return {
        hide() { events.push(['hide']); },
        trigger(event) { events.push([event]); },
      };
    },
    setTimeout(callback, delay) { timers.push({callback, delay}); },
  };
  vm.createContext(context);
  if (start !== -1) vm.runInContext(page.slice(start, end), context);
  return {context, events, timers, ui};
}
{
  const {context, events, timers, ui} = setup();
  assert.equal(context.openDone('_DONE_'), true);
  assert.deepEqual(events.splice(0), [['original', '_DONE_']]);
  assert.equal(timers.length, 0);
  context.ca_done_override = true;
  assert.equal(context.openDone('progress'), false);
  assert.equal(context.ca_done_override, true);
  assert.deepEqual(events.splice(0), [['original', 'progress']]);
  assert.equal(context.openDone('_DONE_'), true);
  context.openDone('_DONE_');
  assert.equal(timers.length, 1, 'CA completion must schedule one dismissal despite duplicate messages');
  assert.deepEqual(events.splice(0), [['original', '_DONE_'], ['hide']]);
  assert.equal(context.ca_done_override, false);
  assert.equal(timers[0].delay, 3000);
  timers.shift().callback();
  assert.deepEqual(events.splice(0), [['click']]);
  assert.equal(ui.cleared, 1, 'The body class must go once the dialog has closed');
  assert.equal(context.donePending, null);
  assert.equal(context.openDone('_DONE_'), true);
  assert.deepEqual(events, [['original', '_DONE_']]);
}
for (const replaceDialog of [true, false]) {
  const {context, events, timers, ui} = setup();
  context.ca_done_override = true;
  context.openDone('_DONE_');
  events.length = 0;
  if (replaceDialog) ui.dialog = {}; else ui.visible = false;
  timers.shift().callback();
  assert.deepEqual(events, [], 'Old timer must not confirm a replacement or closed dialog');
  assert.equal(ui.cleared, 1);
}
{
  const {context, events, timers, ui} = setup();
  context.ca_done_override = true;
  context.openDone('_DONE_');
  ui.dialog = {};
  events.length = 0;
  context.openDone('_DONE_');
  assert.deepEqual(events.splice(0), [['original', '_DONE_']], 'Ordinary successor completion must not be suppressed');
  context.ca_done_override = true;
  context.openDone('_DONE_');
  assert.equal(timers.length, 2, 'Successor CA completion must get its own dismissal');
  const successor = context.donePending;
  events.length = 0;
  timers.shift().callback();
  assert.deepEqual(events, []);
  assert.equal(context.donePending, successor, 'Old timer must not clear successor guard');
  timers.shift().callback();
  assert.deepEqual(events, [['click']]);
  assert.equal(context.donePending, null);
}
console.log('PASS: passthrough, duplicate completion, delayed dismissal, closed/replaced dialogs, and successor completion');
