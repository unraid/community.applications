const { assert } = require('./chatty.cjs');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const plugin = path.join(__dirname, '../source/community.applications/usr/local/emhttp/plugins/community.applications');
const page = fs.readFileSync(path.join(plugin, 'Apps.page'), 'utf8');
const helpers = fs.readFileSync(path.join(plugin, 'javascript/helpers.js'), 'utf8');
const nav = helpers.match(/function caRenderPageNavigation\(navigationData\) \{[\s\S]*?\n\}/);
const start = page.match(/function updateDisplay\(content, append\) \{([\s\S]*?)\n\tif \(isStructured\) \{/);
assert.ok(nav && start, 'pagination and display functions exist');

const data = { nextpage: 5, totalApps: 48, maxPerPage: 12 };
const context = { data, $: { isArray: Array.isArray }, caUpdateAlphaBar() {} };
vm.runInNewContext(nav[0] + '\nfunction beginDisplay(content, append) {' + start[1] + '\n}\n', context);

context.beginDisplay({ cards: [], totalApps: 0, pageNumber: 1 }, false);
assert.equal(data.nextpage, 0, 'empty search clears the previous search page');
assert.equal(data.totalApps, 0, 'an empty search sets the number of apps to zero');

data.nextpage = 5;
context.beginDisplay({ cards: [], totalApps: 0, pageNumber: 1 }, true);
assert.equal(data.nextpage, 0, 'an empty appended page also clears stale navigation');

console.log('PASS: empty search results clear stale pagination');
