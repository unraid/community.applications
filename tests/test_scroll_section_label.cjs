const { assert } = require('./chatty.cjs');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const root = path.join(__dirname, '../source/community.applications/usr/local/emhttp/plugins/community.applications');
const page = fs.readFileSync(path.join(root, 'Apps.page'), 'utf8');
const helpers = fs.readFileSync(path.join(root, 'javascript/helpers.js'), 'utf8');
const index = page.match(/function caUpdateAlphaBar\(entries\) \{[\s\S]*?(?=function caUpdateDisplayCount\(\))/);
const lookup = helpers.match(/function caAlphaEntryFor\(list, globalIndex\) \{[\s\S]*?\n\}/);
assert.ok(index && lookup, 'section label functions exist');

const data = { maxPerPage: 24, alphaWheelActive: false };
const label = { exists: false, visible: false, text: '', css: {} };
let timers = [];
const $label = {
	get length() { return label.exists ? 1 : 0; },
	stop() { return this; },
	hide() { label.visible = false; return this; },
	fadeOut() { label.visible = false; return this; },
	text(value) { label.text = value; return this; },
	css(value) { label.css = value; label.visible = value.display === 'block'; return this; },
};
const $ = (selector) => {
	if (selector === '.mainArea') {
		return [{ getBoundingClientRect: () => ({ top: 180, bottom: 1080, left: 200, width: 800 }) }];
	}
	if (selector === '#caAlphaFlash') return $label;
	if (selector.startsWith('<div')) return { appendTo() { label.exists = true; return $label; } };
	return { text() {} };
};
$.isArray = Array.isArray;
const context = {
	$, data, window: { innerHeight: 780 },
	setTimeout(fn, ms) { timers = [{ fn, ms }]; return 1; },
	clearTimeout() { timers = []; },
};
vm.runInNewContext(lookup[0] + '\n' + index[0], context);

context.caUpdateAlphaBar([{ l: 'b', i: 30 }, { l: '#', i: 0 }, { l: 'a', i: 5 }]);
context.caUpdateAlphaActive(0);
assert.equal(label.visible, false, 'no label before the user scrolls');

data.alphaWheelActive = true;
context.caUpdateAlphaActive(6);
assert.equal(label.text, 'A', 'the label shows the letter of the first visible app');
assert.equal(label.visible, true, 'the label appears once the user scrolls');
assert.equal(label.css.left, '600px', 'centered across the card area');
assert.equal(label.css.top, '280px', 'middle of the top third of the visible card area');

assert.equal(timers[0].ms, 1500, 'the label stays for a second and a half');
timers[0].fn();
assert.equal(label.visible, false, 'fades after the delay');
context.caUpdateAlphaActive(7);
assert.equal(label.visible, false, 'stays hidden within the same section and page');
context.caUpdateAlphaActive(31);
assert.equal(label.text, 'B', 'the label shows the letter of the next section');
assert.equal(label.visible, true, 'returns for the next section');

context.caUpdateAlphaBar([{ l: '2026', i: 0, p: 'y', fl: 'Dec 2026' }, { l: 'Nov', i: 40, fl: 'Nov 2026' }]);
context.caUpdateAlphaActive(45);
assert.equal(label.text, 'Nov 2026', 'dates use the full label');

context.caUpdateAlphaBar(null);
assert.equal(label.visible, false, 'hidden at once when the list has no index');
context.caUpdateAlphaActive(3);
assert.equal(label.visible, false, 'the label stays hidden while the list has no index');
console.log('scroll section label: ok');
