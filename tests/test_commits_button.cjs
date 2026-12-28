const { assert } = require('./chatty.cjs');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const { test } = require('./chatty.cjs');

const root = path.join(__dirname, '../source/community.applications/usr/local/emhttp/plugins/community.applications');
const source = fs.readFileSync(path.join(root, 'javascript/helpers.js'), 'utf8');
const toggle = source.match(/function caToggleCommits\([^)]*\) \{[\s\S]*?\n\}/);
assert.ok(toggle, 'caToggleCommits exists');

// A panel small enough for caToggleCommits: one button, a title and the content.
function panel({ changeLog = true } = {}) {
	const state = { changeLog, showing: false, posts: [], lists: [], hidden: false, label: 'Commits', title: 'Change Log', measured: 0 };
	const blank = () => {
		const node = { length: 1, texts: [], text(v) { node.texts.push(v); return node; }, html() { assert.fail('commit data must be added as text'); } };
		for (const name of ['append', 'appendTo', 'attr', 'empty', 'closest']) node[name] = () => node;
		return node;
	};
	const content = { children(selector) {
		if (selector) return state.lists[0] || { length: 0 };
		return { not: () => ({ length: state.changeLog ? 1 : 0 }) };
	} };
	const box = {
		children: () => content,
		hasClass: () => state.showing,
		toggleClass(name, on) { state.showing = on; },
		find: () => ({ text(v) { state.title = v; } }),
	};
	const button = { closest: () => box, text(v) { state.label = v; }, hide() { state.hidden = true; }, attr: () => 'https://raw.githubusercontent.com/a/b/main/a.plg' };
	const $ = html => {
		const node = blank();
		if (html.includes('caCommitList')) node.appendTo = () => { state.lists.push(node); return node; };
		return node;
	};
	$.isArray = Array.isArray;
	$.each = (list, fn) => list.forEach((item, i) => fn(i, item));
	$.post = (url, params) => {
		state.posts.push(params);
		const request = { done(fn) { state.done = fn; return request; }, fail(fn) { state.fail = fn; return request; } };
		return request;
	};
	const context = { $, execURL: '/exec', tr: text => text, caIsPublicHttpUrlJs: () => true, caScrollToSectionTop() {}, caInitSidebarReadmore() { state.measured++; } };
	vm.runInNewContext(toggle[0], context);
	return { state, click: () => context.caToggleCommits(button) };
}

test('commits are requested once, on the first click', () => {
	const { state, click } = panel();
	assert.equal(state.posts.length, 0, 'nothing is requested before the first click');
	click();
	assert.equal(state.posts[0].action, 'caFetchPluginCommits', 'the first click asks the server for the plugin commits');
	assert.deepEqual([state.title, state.label], ['Commits', 'Change Log'], 'the panel shows Commits and the button offers the change log');
	state.done({ ok: true, source: 'a/b', url: 'https://github.com/a/b', commits: [{ title: '<b>x</b>', body: '<script>', author: 'a', date: 'd', url: 'https://github.com/a/b/commit/1' }] });
	click();
	assert.deepEqual([state.title, state.label], ['Change Log', 'Commits'], 'the second click goes back to the change log');
	click();
	assert.equal(state.posts.length, 1, 'opening the commits again does not request them again');
	assert.equal(state.hidden, false, 'the button stays while there is a change log to go back to');
});

test('a failed request shows a message', () => {
	const { state, click } = panel();
	click();
	state.done({ ok: false });
	assert.equal(state.lists[0].texts.at(-1), "Commits can't be loaded", 'the panel says the commits cannot be loaded');
});

test('without a change log there is no button back to an empty panel', () => {
	const { state, click } = panel({ changeLog: false });
	click();
	assert.equal(state.hidden, true, 'the button is hidden when there is no change log');
});

test('a change log that fails after switching back leaves no button to it', () => {
	const { state, click } = panel();
	click();
	click();
	assert.equal(state.hidden, false, 'the button is there while the change log can still load');
	state.changeLog = false;
	click();
	assert.equal(state.hidden, true, 'the button is hidden once the change log has failed');
	assert.equal(state.posts.length, 1, 'switching back and forth asked for the commits only once');
});

test('an expanded section grows when pictures load late', () => {
	const css = fs.readFileSync(path.join(root, 'skins/Narrow/styles/community.applications.css'), 'utf8');
	assert.match(css, /\.popup_readmore > \.caReadmoreContent\.readmore-js-expanded \{\s*height: unset !important;/, 'an expanded section has no fixed height');
});
