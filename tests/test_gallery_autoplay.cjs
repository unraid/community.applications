// Run with: node tests/test_gallery_autoplay.cjs
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const page = fs.readFileSync(path.join(__dirname, '../source/community.applications/usr/local/emhttp/plugins/community.applications/Apps.page'), 'utf8');
const match = page.match(/^function caAttachYTPlayer\([^]*?^}/m);
assert.ok(match, 'YouTube player attachment must exist');

const videoUrl = 'https://youtu.be/example';
const iframe = {id: 'player', src: 'https://www.youtube.com/embed/example'};
const popup = {isOpen: true, currItem: {src: videoUrl}, content: {find: () => [iframe]}};
let events;
let timer;
let delay;
let plays = 0;
let player;
const context = vm.createContext({
  document: {documentElement: {contains: node => node === iframe}},
  window: {caYTApiReady: true, caYTPlayers: {}, caAutoplayVideos: false},
  $: {magnificPopup: {instance: popup}},
  YT: {Player: function(id, options) {
    assert.equal(id, iframe.id);
    events = options.events;
    player = {playVideo() { plays++; }};
    return player;
  }},
  setTimeout(callback, ms) { timer = callback; delay = ms; },
});
vm.runInContext(match[0], context);

context.caAttachYTPlayer(iframe, videoUrl);
assert.equal(typeof events?.onReady, 'function', 'The player must receive an autoplay readiness callback');
events.onReady({target: player});
assert.equal(timer, undefined, 'Disabled autoplay must leave playback manual');

context.window.caAutoplayVideos = true;
events.onReady({target: player});
assert.equal(delay, 250, 'Enabled autoplay waits 250 ms');
timer();
assert.equal(plays, 1, 'Enabled autoplay starts the active video');

popup.currItem.src = 'https://youtu.be/another';
events.onReady({target: player});
timer();
assert.equal(plays, 1, 'A stale player must not start after a slide change');

popup.currItem.src = videoUrl;
events.onReady({target: player});
const oldTimer = timer;
context.caAttachYTPlayer(iframe, videoUrl);
oldTimer();
assert.equal(plays, 1, 'An old timer must not start a reopened copy of the same video');
events.onReady({target: player});
timer();
assert.equal(plays, 2, 'The reopened player can start after its own delay');
console.log('PASS: gallery autoplay setting, delay, and stale slide guard');
