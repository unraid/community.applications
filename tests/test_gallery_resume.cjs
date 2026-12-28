// Run with: node tests/test_gallery_resume.cjs
const { assert } = require('./chatty.cjs');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const page = fs.readFileSync(path.join(__dirname, '../source/community.applications/usr/local/emhttp/plugins/community.applications/Apps.page'), 'utf8');
function source(name) {
  const result = page.match(new RegExp('^function ' + name + '\\([^]*?^}', 'm'));
  assert.ok(result, `${name} must exist`);
  return result[0];
}
let seconds = 95.8;
let attached = 0;
const videoUrl = 'https://youtu.be/example';
const iframe = {id: 'player'};
const popup = {content: {find: () => [iframe]}, currItem: {type: 'iframe', src: videoUrl}, isOpen: false};
const context = vm.createContext({
  $: {magnificPopup: {instance: popup}, extend: Object.assign},
  // MagnificPopup detaches the old content before emitting BeforeChange.
  document: {querySelector: () => null},
  window: {caYTPlayers: {player: {url: videoUrl, player: {getCurrentTime: () => seconds}}}, caVideoTimes: {}},
  location: {origin: 'https://example.invalid'}, caYtParams: '?autoplay=1',
  caMfpRenderThumbsStrip() {}, caMfpBindGalleryScroll() {},
  caMfpUpdateActiveThumb() {}, caMfpUpdateFullSizeLink() {},
  caAttachYTPlayer() { attached++; },
});
for (const name of ['caCaptureActiveYTTime', 'caBuildYouTubeIdParams', 'caWithVideoResumeCallbacks']) {
  vm.runInContext(source(name), context);
}
const callbacks = context.caWithVideoResumeCallbacks({});
callbacks.beforeChange.call(popup);
assert.equal(context.window.caVideoTimes[videoUrl], 95.8, 'Switching away must save the detached player timestamp');
assert.match(context.caBuildYouTubeIdParams('example', videoUrl), /&start=95(?:&|$)/, 'Returning must restore the saved timestamp');
seconds = 0;
callbacks.beforeChange.call(popup);
assert.equal(context.window.caVideoTimes[videoUrl], 0, 'Seeking to the beginning must replace an older timestamp');
assert.doesNotMatch(context.caBuildYouTubeIdParams('example', videoUrl), /&start=95/, 'a video rewound to the start does not resume at the old time');
callbacks.change.call(popup);
assert.equal(attached, 0, 'Do not attach the player before the iframe is mounted');
callbacks.afterChange.call(popup);
assert.equal(attached, 0, 'The initial detached popup waits for Open');
popup.isOpen = true;
callbacks.open.call(popup);
assert.equal(attached, 1, 'opening the popup attaches the player once');
callbacks.afterChange.call(popup);
assert.equal(attached, 2, 'Later slides attach after mounting');
console.log('PASS: detached player capture, resume URL, zero-time overwrite, mounted iframe lifecycle');
