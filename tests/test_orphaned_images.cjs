// Run with: node tests/test_orphaned_images.cjs
// The page side of the orphaned images in the Action Centre: when the list loads, and the removal of several images.
const { assert, test } = require('./chatty.cjs');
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

function harness(category, cards = 0) {
  const state = {category, cards, html: 'old', busy: false}, queue = [], dialogs = [], log = [];
  const $ = selector => {
    const el = {
      length: selector === '#templates_content .ca_NoAppsFound' ? Number(state.cards === 0) : 0,
      data: () => state.category,
      empty() {state.html = '';}, html(value) {state.html = value;},
      toggleClass: (name, on) => {state.card = !on;}, addClass() {state.busy = true; return el;}, removeClass() {state.busy = false; return el;},
      map: () => ({get: () => []}), each: () => el,
    };
    return el;
  };
  const request = (options, callback) => queue.push({options, callback});
  const ctx = vm.createContext({$, post: request, postNoSpin: request, swal: (options, callback) => dialogs.push({options, callback}),
    setTimeout: fn => fn(), mySpinner() {}, enableSearch() {}, disableSearch() {}, caUpdateOrphanSelection() {},
    caHtmlText: text => String(text).replace(/</g, '&lt;'), sprintf: (text, value) => text.replace('%s', value),
    actionCentre: () => log.push('actionCentre')});
  for (const name of ['caOnActionCentre', 'caSyncOrphanedImages', 'caShowOrphanedImages', 'removeOrphanedImages', 'caRemoveNextImage'])
    vm.runInContext(source(name), ctx);
  const images = names => ({length: names.length, map: () => ({get: () => names.map(name => ({id: 'id-' + name, name}))})});
  return {state, queue, dialogs, log, ctx, images,
    answer(action, result) {
      const {options, callback} = queue.shift();
      assert.equal(options.action, action, `the next request is ${action}`);
      callback(result);
      return options;
    }};
}

test('the list belongs to the Action Centre only', () => {
  const other = harness('installed_apps');
  other.ctx.caSyncOrphanedImages();
  assert.equal(other.state.html, '', 'another view clears the list');
  assert.equal(other.queue.length, 0, 'another view does not ask for the list');

  const h = harness('action_centre');
  h.ctx.caSyncOrphanedImages();
  h.answer('getOrphanedImages', {html: 'new'});
  assert.equal(h.state.html, 'new', 'the Action Centre draws the list');
  h.ctx.caSyncOrphanedImages();
  h.state.category = 'installed_apps';
  h.answer('getOrphanedImages', {html: 'late', hasKeepList: true});
  assert.equal(h.state.card, true, 'the settings offer to clear the Keep list when there is one, on any view');
  assert.equal(h.state.html, 'new', 'a late reply is ignored after leaving the Action Centre');
});

test('ticked images stay ticked when the list is drawn again', () => {
  const rows = [{id: 'a', ticked: true}, {id: 'b', ticked: false}];
  const wrap = row => ({closest: () => wrap(row), attr: () => row.id, find: () => ({prop: (name, value) => {row.ticked = value;}})});
  const $ = selector => typeof selector !== 'string' ? wrap(selector) : {
    data: () => 'action_centre', toggleClass() {}, length: 0, html() {rows.forEach(row => {row.ticked = false;});},
    map: fn => ({get: () => rows.filter(row => row.ticked).map(row => fn.call(row))}), each: fn => rows.forEach(row => fn.call(row))};
  const ctx = vm.createContext({$, caUpdateOrphanSelection() {}});
  for (const name of ['caOnActionCentre', 'caShowOrphanedImages']) vm.runInContext(source(name), ctx);
  ctx.caShowOrphanedImages({html: 'new', count: 2});
  assert.deepEqual(rows.map(row => row.ticked), [true, false], 'only the ticked image is ticked again');
});

test('nothing is removed without a confirmation', () => {
  const h = harness('action_centre');
  h.ctx.removeOrphanedImages(h.images([]));
  assert.equal(h.dialogs.length, 0, 'no selection does not ask');
  h.ctx.removeOrphanedImages(h.images(['<b>']));
  assert.ok(h.dialogs[0].options.text.includes('&lt;b>'), 'the name in the question is escaped');
  h.dialogs[0].callback(false);
  assert.equal(h.queue.length, 0, 'Cancel removes nothing');
});

test('several images are removed one after another', () => {
  const h = harness('action_centre', 1);
  h.ctx.removeOrphanedImages(h.images(['a', 'b', 'c']));
  h.dialogs[0].callback(true);
  assert.equal(h.queue.length, 1, 'one request at a time');
  assert.equal(h.answer('removeOrphanedImage', {status: 'ok'}).image, 'id-a', 'the first image is removed');
  h.answer('removeOrphanedImage', {status: 'failed', message: 'in use'});
  assert.equal(h.answer('removeOrphanedImage', {status: 'ok'}).image, 'id-c', 'a failure does not stop the rest');
  assert.equal(h.state.busy, true, 'the list cannot be clicked meanwhile');
  h.answer('getOrphanedImages', {html: 'left', count: 1, kept: 0});
  assert.equal(h.state.busy, false, 'the list can be clicked again');
  assert.ok(/b<br>in use/.test(h.dialogs[1].options.text), 'the failed image and the reason are shown');
  assert.deepEqual(h.log, [], 'the Action Centre stays open');
});

test('the Action Centre closes when nothing is left', () => {
  for (const [cards, kept, expected] of [[0, 0, ['actionCentre']], [1, 0, []], [0, 1, []]]) {
    const h = harness('action_centre', cards);
    for (const start of [() => h.ctx.caRemoveNextImage([], []), () => h.ctx.caSyncOrphanedImages()]) {
      h.log.length = 0;
      start();
      h.answer('getOrphanedImages', {html: '', count: 0, kept});
      assert.deepEqual(h.log, expected, `${cards} cards and ${kept} kept images: ${expected.length ? 'ask the server again' : 'stay'}`);
    }
  }
  const h = harness('action_centre', null);
  h.ctx.caSyncOrphanedImages();
  h.answer('getOrphanedImages', {html: '', count: 0, kept: 0});
  assert.deepEqual(h.log, [], 'cards that have not loaded yet do not close it');
});

test('the page asks for the list, and its buttons work', () => {
  assert.match(source('updateDisplay'), /if \(!append\) caSyncOrphanedImages\(\);/, 'every new display loads the list');
  assert.match(page, /restoreStateMenu = false;\s+caSyncOrphanedImages\(\);/, 'a restored menu selection loads the list');

  const plugin = path.join(__dirname, '../source/community.applications/usr/local/emhttp/plugins/community.applications');
  const code = fs.readFileSync(path.join(plugin, 'javascript/clickHandlers.js'), 'utf8')
    .match(/\t\/\* Orphaned images in the Action Centre[^]*?\n\t\/\*\*/)[0].slice(0, -4);
  const handlers = {}, calls = [];
  const row = {length: 1, attr: () => 'sha256:1'};
  const element = {on: (event, selector, handler) => {handlers[`${event} ${selector}`] = handler;}, closest: () => row,
    has: () => 'ticked rows', prop: (name, value) => calls.push([name, value]), length: 2, addClass: name => calls.push(['class', name])};
  vm.runInNewContext(code, {$: () => element, caUpdateOrphanSelection: () => calls.push('selection'),
    removeOrphanedImages: rows => calls.push(['remove', rows]), caShowOrphanedImages: result => calls.push(['show', result]),
    setupActionCentre: () => calls.push('menu'), post: (options, callback) => {calls.push(JSON.stringify(options)); callback('list');}});
  const click = name => {calls.length = 0; handlers[name].call({}); return calls.slice();};
  assert.deepEqual(click('change .caOrphanSelect'), ['selection'], 'a tick updates the buttons');
  assert.deepEqual(click('click .caOrphansAll'), [['checked', true], 'selection'], 'Select all ticks every image');
  assert.deepEqual(click('click .caOrphansRemove'), [['remove', 'ticked rows']], 'Remove selected takes the ticked images');
  assert.deepEqual(click('click .caOrphanRemove'), [['remove', row]], 'Remove takes its own image');
  assert.deepEqual(click('click .caOrphanKeep'), ['{"action":"keepOrphanedImage","image":"sha256:1"}', ['show', 'list']], 'Keep sends its image and draws the new list');
  assert.deepEqual(click('click .caOrphansShowKept'), ['{"action":"showKeptImages"}', ['show', 'list']], 'Show again draws the list');
  assert.deepEqual(click('click .caClearKeptImages'), ['{"action":"clearKeptImages"}', ['show', 'list'], 'menu'], 'Clear in the settings updates the list and the menu');

  const settings = fs.readFileSync(path.join(plugin, 'skins/Narrow/skin.html'), 'utf8').split("class='settingsContainer'")[1];
  assert.ok(settings.includes('caClearKeptImages'), 'the settings can clear the Keep list when the Action Centre is hidden');
  assert.ok(settings.includes("caKeptImagesCard <?=is_file(CA_PATHS['keptImages']) ? '' : 'ca_hide'?>"), 'the page starts with that setting only when there is a Keep list');
  const server = fs.readFileSync(path.join(plugin, 'include/exec.php'), 'utf8');
  for (const action of ['getOrphanedImages', 'keepOrphanedImage', 'showKeptImages', 'clearKeptImages', 'removeOrphanedImage'])
    assert.ok(new RegExp(`case '${action}':\\s+${action}\\(\\);\\s+break;`).test(server), `the server answers ${action}`);
  assert.match(server.match(/^function saveSettings\([^]*?^}/m)[0], /unlink\(CA_PATHS\['keptImages'\]\)/, 'a factory reset forgets the kept images');
});
