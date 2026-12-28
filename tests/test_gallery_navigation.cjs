// Run with: node tests/test_gallery_navigation.cjs
const { assert } = require('./chatty.cjs');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const payload = path.join(__dirname, '../source/community.applications/usr/local/emhttp/plugins/community.applications');
const page = fs.readFileSync(path.join(payload, 'Apps.page'), 'utf8');
function source(name) {
  const match = page.match(new RegExp('^function ' + name + '\\([^]*?^}', 'm'));
  assert.ok(match, `${name} must exist`);
  return match[0];
}
const handlers = {};
const moves = [];
let now = 1000;
const wrap = {
  clientHeight: 800,
  addEventListener(name, fn) { assert.ok(!handlers[name], 'No duplicate event listeners'); handlers[name] = fn; },
  removeEventListener(name) { delete handlers[name]; },
};
const popup = {wrap: [wrap], items: [{}, {}, {}], next() { moves.push('next'); }, prev() { moves.push('prev'); }};
const context = vm.createContext({$: {magnificPopup: {instance: popup}}, Date: {now: () => now}});
vm.runInContext(source('caMfpBindGalleryScroll'), context);
context.caMfpBindGalleryScroll();
function wheel(delta, extras = {}) {
  now += 16;
  handlers.wheel({target: {closest: () => null}, deltaX: delta, deltaY: 0, deltaMode: 0, preventDefault() {}, ...extras});
}
[10, 10, 40, 30, 20, 10, 5, 2, 1, 1].forEach(value => wheel(value));
assert.deepEqual(moves, ['next'], 'One swipe plus momentum advances once');
[4, 8, 8].forEach(value => wheel(value));
assert.deepEqual(moves, ['next', 'next'], 'A fresh light swipe works with a stationary pointer');
for (let i = 0; i < 500; i++) wheel(25);
assert.equal(moves.length, 2, 'A long sustained swipe still advances once');
for (let i = 0; i < 20; i++) wheel(1);
wheel(-20);
assert.deepEqual(moves, ['next', 'next', 'prev'], 'a swipe the other way goes back');
now += 200;
wheel(60, {ctrlKey: true});
assert.equal(moves.length, 3, 'Pinch zoom does not navigate');
// A new slow swipe after actual silence must accumulate even 2px events.
now += 1000;
for (let i = 0; i < 20; i++) wheel(2);
assert.equal(moves.length, 4, 'A slow fresh swipe after silence must not remain consumed');
for (let i = 0; i < 100; i++) wheel(1);
assert.equal(moves.length, 4, 'An uninterrupted tiny momentum tail must not rearm itself');
function swipe(dx, dy = 0) {
  handlers.touchstart({target: {closest: () => true}, touches: [{clientX: 200, clientY: 100}]});
  handlers.touchend({changedTouches: [{clientX: 200 + dx, clientY: 100 + dy}], preventDefault() {}});
}
swipe(-100); swipe(100); swipe(10, 100);
assert.deepEqual(moves.slice(4), ['next', 'prev'], 'Touch swipe direction and vertical gesture rejection');
context.caMfpBindGalleryScroll();
const priorMoves = moves.length;
wheel(20);
for (let i = 0; i < 10; i++) wheel(2);
for (let i = 0; i < 7; i++) wheel(3);
assert.equal(moves.length, priorMoves + 1, 'Uninterrupted small momentum must not rearm from a stale meaningful-event timestamp');
now += 200;
wheel(20);
assert.equal(moves.length, priorMoves + 2, 'Actual silence still permits a fresh gesture');
context.caMfpBindGalleryScroll();
wheel(20);
for (let i = 0; i < 10; i++) wheel(1);
const beforeQuietSwipe = moves.length;
for (let i = 0; i < 6; i++) wheel(3.5);
assert.equal(moves.length, beforeQuietSwipe + 1, 'A slow new swipe works after a long tiny momentum tail');
popup.caGalleryScrollCleanup();
assert.equal(Object.keys(handlers).length, 0, 'Close removes gesture listeners');

// Exercise the actual bundled MagnificPopup boundary methods.
const lib = fs.readFileSync(path.join(payload, 'javascript/libraries.js'), 'utf8');
const methods = lib.match(/next:function\(\)\{var e=M\(m.index\+1\).*?(?=,goTo:function)/)[0];
const buttons = lib.match(/updateGalleryButtons:function\(\)\{.*?(?=\}\}\}\),"retina")/)[0] + '}';
const arrow = () => ({show() { this.visible = true; return this; }, prop(k, v) { this[k] = v; return this; }, attr(k, v) { this[k] = v; return this; }});
const gallery = {index: 0, items: [{}, {}, {}], st: {gallery: {loop: false}}, updateItemHTML() {}, arrowPrev: arrow(), arrowNext: arrow()};
const nav = vm.runInNewContext('({' + methods + ',' + buttons + '})', {m: gallery, M: i => (i + gallery.items.length) % gallery.items.length});
for (const [index, left, right] of [[0, true, false], [1, false, false], [2, false, true], [0, true, false]]) {
  gallery.index = index; nav.updateGalleryButtons();
  assert.ok(gallery.arrowPrev.visible && gallery.arrowNext.visible, `item ${index + 1} of 3: both arrows are visible`);
  assert.equal(gallery.arrowPrev.disabled, left, `item ${index + 1} of 3: the left arrow is ${left ? 'disabled' : 'enabled'}`); assert.equal(gallery.arrowNext.disabled, right, `item ${index + 1} of 3: the right arrow is ${right ? 'disabled' : 'enabled'}`);
  assert.equal(gallery.arrowPrev['aria-disabled'], String(left), `item ${index + 1} of 3: screen readers are told the same about the left arrow`);
}
nav.prev(); assert.equal(gallery.index, 0, 'previous on the first item stays there without looping');
gallery.index = 2; nav.next(); assert.equal(gallery.index, 2, 'next on the last item stays there without looping');

// Run each real initializer's beforeOpen callback with the bundled navigation.
for (const name of ['showSidebarApp', 'showRepoPopup']) {
  const beforeOpen = source(name).match(/beforeOpen: (function\(\) \{[^]*?)\n\s*},\n\s*afterClose:/);
  assert.ok(beforeOpen, `${name} must configure gallery navigation`);
  const configure = vm.runInNewContext('(' + beforeOpen[1] + '\n})', {closeSidebar() {}});
  for (const count of [1, 2, 3]) {
    gallery.items = Array.from({length: count}, () => ({}));
    gallery.arrowPrev = arrow(); gallery.arrowNext = arrow();
    configure.call(gallery);
    gallery.index = count - 1;
    nav.updateGalleryButtons();
    nav.next();
    assert.equal(gallery.index, 0, `${name}: next wraps to first`);
    nav.prev();
    assert.equal(gallery.index, count - 1, `${name}: previous wraps to last`);
    if (count > 1) {
      assert.notEqual(gallery.arrowPrev.disabled, true, `${name}: the left arrow works with ${count} items`);
      assert.notEqual(gallery.arrowNext.disabled, true, `${name}: the right arrow works with ${count} items`);
    } else {
      assert.equal(gallery.st.gallery.loop, false, 'Single-item videos must not reload');
    }
  }
}

// The expand action must pause/read before opening the original URL.
let button;
let calls = [];
const iframe = {id: 'video'};
const media = {currItem: {type: 'iframe', src: 'https://www.youtube.com/watch?v=example&t=12&list=playlist'}, content: {find: s => s === 'iframe' ? [iframe] : {remove() {}}, append(b) { button = b; }}};
const $ = () => ({attr() { return this; }, append() { return this; }, on(name, fn) { this[name] = fn; return this; }});
$.magnificPopup = {instance: media};
const mediaContext = vm.createContext({$, URL, document: {baseURI: 'https://example.invalid'}, tr: s => s, window: {
  caVideoTimes: {}, caYTPlayers: {video: {url: media.currItem.src, player: {pauseVideo() { calls.push('pause'); }, getCurrentTime() { calls.push('time'); return 83.9; }}}},
  open(url, target, features) { calls.push({url, target, features}); },
}});
for (const name of ['caMfpPauseVideo', 'caMfpUpdateFullSizeLink']) vm.runInContext(source(name), mediaContext);
function expand() { mediaContext.caMfpUpdateFullSizeLink(); button.click({preventDefault() {}, stopImmediatePropagation() {}}); }
expand();
assert.deepEqual(calls.slice(0, 2), ['pause', 'time'], 'the video is paused before its time is read');
let opened = new URL(calls[2].url);
assert.equal(opened.searchParams.get('t'), '83', 'the video opens at the second it was paused'); assert.equal(opened.searchParams.getAll('t').length, 1, 'the address has only one start time');
assert.equal(opened.searchParams.get('v'), 'example', 'the address keeps the video'); assert.equal(opened.searchParams.get('list'), 'playlist', 'the address keeps the playlist');
assert.equal(calls[2].target, '_blank', 'the video opens in a new tab'); assert.equal(calls[2].features, 'noopener,noreferrer', 'the new tab cannot reach this page');
media.currItem = {type: 'image', src: 'https://example.invalid/image.png'}; calls = []; expand();
assert.equal(calls.length, 1, 'opening an image only opens a tab'); assert.equal(calls[0].url, media.currItem.src, 'the new tab shows the original image');
console.log('PASS: swipe gestures, lifecycle cleanup, gallery wrapping and single-item boundaries, pause/timestamp/new-tab actions');
