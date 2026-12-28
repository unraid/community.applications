// Run with: node tests/test_gallery_autoplay.cjs
const { assert } = require('./chatty.cjs');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const page = fs.readFileSync(path.join(__dirname, '../source/community.applications/usr/local/emhttp/plugins/community.applications/Apps.page'), 'utf8');
const attach = page.match(/^function caAttachYTPlayer\([^]*?^}/m);
const pause = page.match(/^function caMfpPauseVideo\([^]*?^}/m);
assert.ok(attach && pause, 'YouTube player attachment and popup pause must exist');

const videoUrl = 'https://youtu.be/example';
const iframe = {id: 'player', src: 'https://www.youtube.com/embed/example'};
const popup = {isOpen: true, currItem: {type: 'iframe', src: videoUrl}, content: {find: () => [iframe]}};
let events;
let timer;
let delay;
let plays = 0;
let pauses = 0;
let player;
const context = vm.createContext({
  document: {documentElement: {contains: node => node === iframe}},
  window: {caYTApiReady: true, caYTPlayers: {}, caVideoTimes: {}, caAutoplayVideos: false},
  $: {magnificPopup: {instance: popup}},
  YT: {Player: function(id, options) {
    assert.equal(id, iframe.id, 'the YouTube player is attached to the video frame of the popup');
    events = options.events;
    player = {playVideo() { plays++; }, pauseVideo() { pauses++; }, getCurrentTime() { return 12; }};
    return player;
  }},
  setTimeout(callback, ms) { timer = callback; delay = ms; },
});
vm.runInContext(attach[0], context);
vm.runInContext(pause[0], context);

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

events.onReady({target: player});
context.caMfpPauseVideo();
assert.equal(pauses, 1, 'Full size pauses the popup player');
timer();
assert.equal(plays, 2, 'Full size cancels pending autoplay for the paused player');
context.caAttachYTPlayer(iframe, videoUrl);
events.onReady({target: player});
timer();
assert.equal(plays, 3, 'A newly attached player can autoplay after cancellation');
console.log('PASS: gallery autoplay setting, delay, stale slide, and Full size cancellation');
