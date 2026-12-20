const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname,
	'../source/community.applications/usr/local/emhttp/plugins/community.applications/Apps.page'), 'utf8');
const block = source.match(/function caRenderSidebarRequires\(\) \{[\s\S]*?\n\}\n/);
assert.ok(block, 'requirements renderer exists');

function render(raw) {
	let sanitized = false;
	const section = {
		value: JSON.stringify(raw),
		output: '',
		attr(name) { return name === 'data-requires' ? this.value : ''; },
		text(value) { this.output = value; return this; },
		html(value) { this.output = value; return this; },
		removeAttr() { return this; },
		removeClass() { return this; },
	};
	const context = {
		$: target => typeof target === 'string'
			? { length: 1, each(callback) { callback.call(section); } }
			: section,
		caProtectSearchMarkers: value => value.replace('//URL:https:', '//URL:guarded:'),
		caSanitizeReadme: value => { sanitized = true; return value; },
		caApplySidebarSearchLinksJs: value => value,
	};
	vm.runInNewContext(`${block[0]}\ncaRenderSidebarRequires();`, context);
	assert.ok(sanitized, 'requirements pass through the sanitizer');
	return section.output;
}

const localAI = '<br>&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;The images for this container are several gigabytes (standard images upwards of ~17 GB, AIO images upwards of ~40 GB). \\r<br>&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;If you receive a &quot;no space left on device&quot; warning during installation, please increase the vDisk size in your Docker settings. \\r<br>&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;Additional image variants are also available: https://localai.io/basics/container/#standard-container-images \\r<br>&nbsp;&nbsp;&nbsp;&nbsp;';
const expected = 'The images for this container are several gigabytes (standard images upwards of ~17 GB, AIO images upwards of ~40 GB).  \nIf you receive a &quot;no space left on device&quot; warning during installation, please increase the vDisk size in your Docker settings.  \nAdditional image variants are also available: https://localai.io/basics/container/#standard-container-images';
assert.equal(render(localAI), expected, 'LocalAI feed text renders as three clean lines');
assert.equal(render('&lt;br&gt;&amp;nbsp;&amp;nbsp;First line\\r&lt;br&gt;&amp;nbsp;&amp;nbsp;Second line'),
	'First line  \nSecond line', 'escaped layout markers render as clean lines');
assert.equal(render('br&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;First line\\r\nbr&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;Second line'),
	'First line  \nSecond line', 'stray br text before indentation is removed');
const baked = localAI.replace(/<br>/g, '\nbr');
assert.equal(render(baked), expected, 'a saved copy with the angle brackets stripped has no br at the end');
assert.equal(render('First line\nbr&nbsp;&nbsp;&nbsp;&nbsp;Second line\nbr'),
	'First line  \nSecond line', 'br before a short indentation or alone on a line is removed');
for (const space of ['&#160;', '&#xA0;', '\u00a0', '&amp;nbsp;']) {
	assert.equal(render('First line&#xD;\nbr' + space.repeat(4) + 'Second line&#xD;\nbr&#xD;'),
		'First line  \nSecond line', 'br is removed before any form of space or line end');
}
// Reading a saved template turns its non-breaking spaces into ordinary ones.
for (const space of [' ', '&nbsp;', '&amp;nbsp;', '&#160;', '\u00a0']) {
	for (const br of ['<br>', '<br />', '&lt;br&gt;', '\nbr', '\n', '\n\nbr', '&#xD;\n<br>', '\r<br><br>']) {
		const edge = br + space.repeat(4);
		const output = render(edge + 'First line' + edge + 'Second line' + edge);
		assert.match(output, /^First line\s+Second line$/, JSON.stringify(edge) + ' leaves nothing at the start or end');
		assert.equal(render(edge.trimStart() + 'Only line' + edge), 'Only line', JSON.stringify(edge) + ' at the very start');
	}
}
assert.equal(render('First line\nbr &nbsp;&nbsp;&nbsp;&nbsp;Second line\nbr&nbsp;&nbsp;'),
	'First line  \nSecond line', 'br is removed with a space before its indentation, or a short one at the end');
assert.equal(render('Pelican Panel\rNeeds the config\r\nbr\tLast line\r'), 'Pelican Panel  \nNeeds the config  \nLast line', 'a carriage return on its own is a line break');
assert.equal(render('Needs //MariaDB\\\\\r<br>and //Redis\\\\'), 'Needs //MariaDB\\\\  \nand //Redis\\\\', 'search links keep their end marker');
assert.equal(render('br0 must exist\nbridge mode'), 'br0 must exist  \nbridge mode', 'words starting with br are preserved');
assert.equal(render('Store logs in C:\\reports before installation.'),
	'Store logs in C:\\reports before installation.', 'literal paths keep their backslash');
assert.equal(render('First line\\r'), 'First line', 'trailing feed padding is removed');
assert.equal(render('First line\\r <br>Second line'),
	'First line  \nSecond line', 'feed padding before a spaced break is removed');
assert.equal(render('First line\\r&nbsp;\nSecond line\\r&nbsp;'), 'First line  \nSecond line', 'feed padding before a non-breaking space is removed');
assert.equal(render('br&nbsp;&nbsp;1. Only line'), '1. Only line', 'br before a two space indentation is removed');
assert.equal(render('br is the language code for Breton.'),
	'br is the language code for Breton.', 'intentional br text is preserved');

assert.equal(render('//URL:https://h.io/x.xml\\\\'), '//URL:guarded://h.io/x.xml\\\\', 'markers are protected before markdown runs');

console.log('PASS: Additional Requirements layout markers render as clean lines');
