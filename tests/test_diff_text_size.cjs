const { assert } = require('./chatty.cjs');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('./chatty.cjs');

const css = fs.readFileSync(path.join(__dirname,
	'../source/community.applications/usr/local/emhttp/plugins/community.applications/skins/Narrow/styles/community.applications.css'), 'utf8')
	.replace(/\/\*[\s\S]*?\*\//g, '');
const rules = [...css.matchAll(/([^{};]+)\{([^{}]*)\}/g)].map(([, selector, body]) => ({ selector: selector.trim(), body }));

test('all text in the Template, Plugin, Diff and CA window is 2rem', () => {
	const content = rules.filter(rule => rule.selector === '#caDiffContent');
	assert.equal(content.length, 1, 'one rule styles the content of the window');
	assert.match(content[0].body, /font-size:\s*2rem;/, 'the content of the window is 2rem');
	// The parts inside inherit that size, so none may set its own.
	const parts = rules.filter(rule => /\.ca_diff|\.caDiffLoadingBox|\.caDiffDownloadProgress|\.ca_entitySub/.test(rule.selector));
	assert.ok(parts.length > 5, 'the rules for the parts inside the window are found');
	for (const { selector, body } of parts) assert.doesNotMatch(body, /font(-size)?:/, `${selector} sets no text size of its own`);
});
