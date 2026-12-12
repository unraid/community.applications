const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const source = fs.readFileSync(path.join(__dirname, '../source/community.applications/usr/local/emhttp/plugins/community.applications/Apps.page'), 'utf8');

function createElement(tagName) {
	return {
		tagName, children: [], attributes: {},
		classList: { values: [], add(value) { this.values.push(value); } },
		setAttribute(name, value) { this.attributes[name] = value; },
		appendChild(child) { this.children.push(child); return child; },
		set textContent(value) { this.children = [{ text: value }]; },
		get textContent() { return this.children.map(child => child.textContent ?? child.text).join(''); },
		set innerHTML(value) {
			this.children = /<img\b/i.test(value) ? [{ tagName: 'img', textContent: '' }] : [{ text: value }];
		},
	};
}
const document = { createElement, createTextNode: text => ({ text }) };
const Awesomplete = { ITEM(text) {
	const li = createElement('li');
	li.innerHTML = String(text);
	return li;
} };

const helper = source.match(/\tfunction caSuggestionItem\([\s\S]*?\n\t}\n\n\tsearchBoxInput/);
const helperCode = helper ? helper[0].replace(/\n\n\tsearchBoxInput$/, '') : '';
const modal = source.match(/\tsearchBoxAwesomplete = new Awesomplete\(searchBoxInput, \{\n([\s\S]*?)\n\t}\);/);
const inline = source.match(/\t\tinlineSearchAwesomplete = new Awesomplete\(inlineSearchInput, \{\n([\s\S]*?)\n\t\t\}\);/);
assert.ok(modal && inline, 'both suggestion renderers exist');

for (const [surface, options] of [['modal', modal[1]], ['inline', inline[1]]]) {
	const item = new Function('document', 'Awesomplete', helperCode + '\nreturn ({' + options + '}).item;')(document, Awesomplete);
	for (const [label, query, marks] of [
		['<img src=x onerror=alert(1)>', 'img', ['img']],
		['A [quoted] & <tag>', '[', ['[']],
		['Aa aa', 'aA', ['Aa', 'aa']],
		['<img src=x>', '', []],
	]) {
		const li = item.call({ count: 3 }, { toString: () => label, replace: () => label }, query, 0);
		assert.ok(!li.children.some(child => child.tagName === 'img'), `${surface} rendered feed markup`);
		assert.equal(li.textContent, label, `${surface} preserved label text`);
		assert.deepEqual(li.children.filter(child => child.tagName).map(child => child.tagName), marks.map(() => 'mark'));
		assert.deepEqual(li.children.filter(child => child.tagName).map(child => child.textContent), marks);
	}
}

console.log('PASS: autocomplete suggestions render text and highlighted DOM nodes');
