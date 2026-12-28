const { assert } = require('./chatty.cjs');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const { test } = require('./chatty.cjs');

const root = path.join(__dirname, '../source/community.applications/usr/local/emhttp/plugins/community.applications');
const context = { URL, tr: text => text, $() {} };
vm.runInNewContext(fs.readFileSync(path.join(root, 'javascript/diff.js'), 'utf8'), context);

test('repository files map to their GitHub page', () => {
	const page = 'https://github.com/a/b/blob/';
	for (const [url, expected] of [
		['https://raw.githubusercontent.com/a/b/main/dir/x.xml', page + 'main/dir/x.xml'],
		['https://raw.githubusercontent.com/a/b/refs/heads/feat/one/x.xml', page + 'refs/heads/feat/one/x.xml'],
		['https://raw.github.com/a/b/master/x.plg?token=1', page + 'master/x.plg'],
		['https://github.com/a/b/raw/main/x.plg', page + 'main/x.plg'],
		['https://www.github.com/a/b/raw/main/x.plg', page + 'main/x.plg'],
		['https://github.com/a/b/blob/main/my%20app.xml', page + 'main/my%20app.xml'],
	]) assert.equal(context.caGithubBlobUrl(url), expected, `${url} maps to its GitHub page`);
});

test('files without a GitHub page get no link', () => {
	for (const url of [
		'https://github.com/a/b/releases/latest/download/x.plg',
		'https://gitlab.com/a/b/-/raw/main/x.xml',
		'https://raw.githubusercontent.com.example.com/a/b/main/x.xml',
		'https://notraw.githubusercontent.com/a/b/main/x.xml',
		'https://notgithub.com/a/b/raw/main/x.xml',
		'https://github.com.example.com/a/b/raw/main/x.xml',
		'https://raw.githubusercontent.com/a/b/main',
		'not a url',
		'',
	]) {
		assert.equal(context.caGithubBlobUrl(url), '', `"${url}" has no GitHub page`);
		assert.doesNotMatch(context.caRenderDevSource('', null, url), /<a /, `"${url}" is shown without a link`);
	}
});

test('both windows show the link after the address, escaped', () => {
	const url = "https://raw.githubusercontent.com/a/b/main/it's.xml";
	for (const right of [null, 'rows']) {
		const html = context.caRenderDevSource('rows', right, url);
		assert.match(html, /it&#039;s\.xml <a class='popUpLink' href='https:\/\/github\.com\/a\/b\/blob\/main\/it&#039;s\.xml' target='_blank' rel='noopener noreferrer'>View on GitHub<\/a><\/div>/, `the ${right ? 'side by side' : 'single'} window shows an escaped View on GitHub link after the address`);
	}
});
