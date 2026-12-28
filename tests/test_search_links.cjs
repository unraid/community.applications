// Run with: node tests/test_search_links.cjs
const { assert } = require('./chatty.cjs');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname,
	'../source/community.applications/usr/local/emhttp/plugins/community.applications/javascript/helpers.js'), 'utf8');
const block = source.match(/^function caApplySidebarSearchLinksJs\([\s\S]*?^\}/m);
assert.ok(block, 'search link renderer exists');

// The doubles hold a list of text nodes. They do not parse HTML or validate the browser's DOM.
function render(nodes, html = 'parsed') {
	const body = { innerHTML: html };
	const doc = {
		body,
		createTextNode: text => text,
		createElement: tag => ({ tag }),
	};
	const context = {
		DOMParser: class { parseFromString() { return doc; } },
		$(target) {
			if (target === body) {
				const all = { find: () => all, addBack: () => all, contents: () => all,
					filter: keep => ({ each: callback => nodes.filter(node => keep.call(node)).forEach(node => callback.call(node)) }) };
				return all;
			}
			const wrapped = { 0: target,
				closest: () => ({ length: target.inLink ? 1 : 0 }),
				text(value) { target.text = value; return wrapped; },
				attr(values) { target.attributes = values; return wrapped; },
				before(...parts) { target.parts = parts.flat().filter(part => part !== ''); return wrapped; },
				remove() { return wrapped; },
			};
			return wrapped;
		},
	};
	vm.runInNewContext(block[0], context);
	assert.equal(context.caApplySidebarSearchLinksJs(html), html, 'the HTML itself is never edited as text');
	return nodes.map(node => node.parts ? node.parts.map(part => part.tag ? { link: part.text, click: part.attributes.onclick } : part) : node.data);
}
const text = (data, inLink = false) => ({ nodeType: 3, data, inLink });
const link = term => ({ link: term, click: `doSidebarSearch(${JSON.stringify(term)});` });

// Two links with a backslash between them: the "//" in an address once opened the tag and added an event handler.
const attack = '<a href="https://x.com/a">https://x.com/a</a> \\ <a href="https://y.com/onmouseover=window.pwn=1//">z</a>';
assert.deepEqual(render([text('https://x.com/a', true), text(' \\ '), text('z', true)], attack), ['https://x.com/a', ' \\ ', 'z'], 'text with an address in a link is not turned into search links');

assert.deepEqual(render([text('Needs //Postgres\\ and //My App\\.')]), [['Needs ', link('Postgres'), ' and ', link('My App'), '.']], 'two marked terms become links and the text around them stays');
assert.deepEqual(render([text('//A\\\\//B\\\\')]), [[link('A'), link('B')]], 'both backslashes are removed');
assert.deepEqual(render([text('See http://tower/x then //Redis\\')]), [['See http://tower/x then ', link('Redis')]], 'an address is not a marker');
assert.deepEqual(render([text('//x");alert(1);("\\')]), [[link('x");alert(1);("')]], 'quotes stay inside the argument');
assert.deepEqual(render([text('//' + 'x'.repeat(201) + '\\'), text('//\\'), text('C:\\reports')]), ['//' + 'x'.repeat(201) + '\\', '//\\', 'C:\\reports'], 'a term that is too long, an empty one and a Windows path are not links');

const protect = source.match(/^function caProtectSearchMarkers\([\s\S]*?^\}/m);
assert.ok(protect, 'search marker protection exists');
const context = {};
vm.runInNewContext(protect[0], context);
const decode = value => value.replace(/&#(\d+);/g, (entity, code) => String.fromCharCode(code));
for (const address of ['https://h.io/o/r/main/my_app.xml', 'https://h.io/_templates_/*a*~b~.xml?x=1&y=2', 'www.h.io/x.xml']) {
	const guarded = context.caProtectSearchMarkers(`Needs //URL:${address}\\\\ first`);
	assert.doesNotMatch(guarded.slice(0, guarded.indexOf('\\')), /https:|www\.|[_*~]/, 'markdown sees no address or formatting');
	const shown = decode(guarded).replace('\\\\', '\\');
	assert.deepEqual(render([text(shown)]), [['Needs ', link('URL:' + address), ' first']], 'the link has the exact address');
	assert.deepEqual(render([text(guarded)]), [['Needs ', link('URL:' + address), ' first']], 'also inside code');
}
assert.equal(context.caProtectSearchMarkers('//**Redis**\\\\ and //_my_app_&#92;&#92;'), '//Redis\\\\ and //_my_app_&#92;&#92;', 'only whole bold terms change');
assert.equal(context.caProtectSearchMarkers('//**URL:https://h.io/x.xml**\\\\'),
	context.caProtectSearchMarkers('//URL:https://h.io/x.xml\\\\'), 'a bold address is the same as a plain one');
for (const other of [
	'See //URL:https://h.io/x.xml',
	'[cdn](//cdn.io/x) [site](https://y.io/z) path C:\\\\',
	'See http://a.io//b and https://y.io/z then C:\\dir',
	'Share //tower/media, docs https://y.io/z , my\\_app',
	'// note **https://y.io/z** then C:\\dir',
	'See https://x.com/a and **bold** text',
]) assert.equal(context.caProtectSearchMarkers(other), other, 'other text is unchanged');

console.log('PASS: Search links are only made from text');
