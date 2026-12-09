// Run with: node tests/test_open_done.cjs
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const page = fs.readFileSync(path.join(__dirname, '../source/community.applications/usr/local/emhttp/plugins/community.applications/Apps.page'), 'utf8');
const start = page.indexOf('const originalOpenDone = openDone;');
const end = page.indexOf('function ca_openPlugin(', start);
const events = [];
const timers = [];
const context = {
  ca_done_override: false,
  openDone(data) { events.push(['original', data]); return data === '_DONE_'; },
  $(selector) {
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
assert.equal(context.openDone('_DONE_'), true);
assert.deepEqual(events.splice(0), [['original', '_DONE_']]);
assert.equal(timers.length, 0);
context.ca_done_override = true;
assert.equal(context.openDone('_DONE_'), true);
context.openDone('_DONE_');
assert.equal(timers.length, 1, 'CA completion must schedule one dismissal despite duplicate messages');
assert.deepEqual(events.splice(0), [['original', '_DONE_'], ['hide']]);
assert.equal(context.ca_done_override, false);
assert.equal(timers[0].delay, 3000);
timers.shift().callback();
assert.deepEqual(events.splice(0), [['click']]);
assert.equal(context.donePending, false);
assert.equal(context.openDone('_DONE_'), true);
assert.deepEqual(events, [['original', '_DONE_']]);
console.log('PASS: ordinary completion, duplicate CA completion, deferred dismissal, and guard reset');
