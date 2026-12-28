const { assert } = require('./chatty.cjs');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const { test } = require('./chatty.cjs');

const source = fs.readFileSync(path.join(__dirname,
	'../source/community.applications/usr/local/emhttp/plugins/community.applications/javascript/helpers.js'), 'utf8');
const block = source.match(/^function caResolveReadmeUrls\([\s\S]*?^\}/m);
assert.ok(block, 'README URL resolver exists');

// The DOM doubles hold one link or image; they do not validate DOMParser.
function resolve(tag, value, sourceUrl) {
	const attr = tag === 'a' ? 'href' : 'src';
	const node = { [attr]: value };
	const body = { innerHTML: '' };
	const context = {
		URL,
		DOMParser: class { parseFromString() { return { body }; } },
		$(target) {
			if (target === body) {
				return { find: selector => ({ each(fn) { if (selector === `${tag}[${attr}]`) fn.call(node); } }) };
			}
			return { attr(name, next) { if (next === undefined) return target[name]; target[name] = next; } };
		},
	};
	vm.runInNewContext(block[0], context);
	context.caResolveReadmeUrls('', sourceUrl);
	return node[attr];
}

const root = 'https://raw.githubusercontent.com/o/r/main/README.md?v=1';
const nested = 'https://raw.githubusercontent.com/o/r/refs/heads/dev/docs/README.md';
const raw = 'https://raw.githubusercontent.com/o/r/';
const web = 'https://github.com/o/r/';

test('relative images load from the repository', () => {
	for (const [value, from, expected] of [
		['img/a.png', root, raw + 'main/img/a.png'],
		['/a.png', root, raw + 'main/a.png'],
		['/shot:1.png', root, raw + 'main/shot:1.png'],
		['img/a.png', nested, raw + 'dev/docs/img/a.png'],
		['../a.png', nested, raw + 'dev/a.png'],
		['a.png?raw=true', root, raw + 'main/a.png?raw=true'],
	]) assert.equal(resolve('img', value, from), expected, `the picture ${value} loads from the repository`);
});

test('relative links open on GitHub', () => {
	for (const [value, from, expected] of [
		['docs/x.md', root, web + 'blob/main/docs/x.md'],
		['/LICENSE', nested, web + 'blob/dev/LICENSE'],
		['#install', nested, web + 'blob/dev/docs/README.md#install'],
		['../../issues', root, web + 'issues'],
	]) assert.equal(resolve('a', value, from), expected, `the link ${value} opens on GitHub`);
});

test('absolute URLs and non-GitHub sources are left alone', () => {
	for (const value of ['https://example.com/a', 'mailto:a@example.com', 'javascript:alert(1)']) {
		assert.equal(resolve('a', value, root), value, `${value} is left alone`);
	}
	assert.equal(resolve('img', 'a.png', 'https://example.com/o/r/main/README.md'), 'a.png', 'a README outside GitHub keeps its relative addresses');
});
