const { assert } = require('./chatty.cjs');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname,
	'../source/community.applications/usr/local/emhttp/plugins/community.applications/Apps.page'), 'utf8');
const block = source.match(/\tif \( \$\("html"\)\.hasClass\("translated-ltr"\)[\s\S]*?\n\t}\n\/\/\tsaveState/);
assert.ok(block, 'translation warning update exists');

let translated = false;
let nextIndex = 0;
const removed = [];
const data = {};
const context = {
	data,
	$: () => ({ hasClass: () => translated }),
	addBannerWarning: () => nextIndex++,
	removeBannerWarning: index => removed.push(index),
};
const update = () => vm.runInNewContext(block[0].replace(/\n\/\/\tsaveState$/, '')
	.replace(/<\?=tr\([^?]*\);\?>/, 'Browser translation detected'), context);

update();
update();
assert.deepEqual(removed, [], 'normal redraws leave the banner rotation alone');

translated = true;
update();
update();
update();
assert.equal(data.translationBanner, 0, 'the first warning can occupy index zero');
assert.equal(nextIndex, 1, 'translated redraws add only one warning');

translated = false;
update();
update();
assert.deepEqual(removed, [0], 'the translation warning is removed only once');
assert.equal(data.translationBanner, undefined, 'the warning is forgotten after it was removed');

console.log('PASS: search redraws do not restart banner rotation');
