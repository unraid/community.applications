// The small functions of helpers.js.
const assert = require('node:assert/strict');
const {load, element, plain} = require('./page_sandbox.cjs');
const {test} = require('node:test');
const page = load([], {}, {execURL: '/exec', postCount: 0});
const run = code => page.eval ? page.eval(code) : require('node:vm').runInContext(code, page);

test('isValidURL accepts an address and nothing else', () => {
	assert.equal(page.isValidURL('https://unraid.net/a?b=c').hostname, 'unraid.net');
	assert.equal(page.isValidURL('not a url'), false);
	assert.equal(page.isValidURL(''), false);
});
test('escapeHTML escapes the characters of a tag, and & first', () => {
	assert.equal(run(`'<b>a & b</b> &lt;'.escapeHTML()`), '&lt;b&gt;a &amp; b&lt;/b&gt; &amp;lt;');
});
test('stripTags removes tags and accepts an empty value', () => {
	assert.equal(page.stripTags('<b>plex</b><img src=x onerror=alert(1)>'), 'plex');
	assert.equal(page.stripTags('a < b'), 'a < b');
	assert.equal(page.stripTags(undefined), '');
});
test('basename gives the part after the last slash', () => {
	assert.equal(run(`'https://x/y/app.plg'.basename()`), 'app.plg');
	assert.equal(run(`'app.plg'.basename()`), 'app.plg');
});
test('uniqueArrayElements keeps the first of each and the order', () => {
	assert.deepEqual(plain(run(`['b','a','b','c','a'].uniqueArrayElements()`)), ['b', 'a', 'c']);
	assert.deepEqual(plain(run(`[].uniqueArrayElements()`)), []);
});
test('makePlural: only one is singular', () => {
	assert.deepEqual([0, 1, 2].map(count => page.makePlural('Application', count)), ['Applications', 'Application', 'Applications']);
});
test('installSort puts plugins in the order in which they start, so that a plugin comes before its add-on', () => {
	const names = [['unassigned.devices-plus'], ['ca'], ['unassigned.devices'], ['ca']];
	assert.deepEqual(names.sort(page.installSort).map(entry => entry[0]), ['ca', 'ca', 'unassigned.devices', 'unassigned.devices-plus']);
});
test('evaluateBoolean knows the texts that mean yes', () => {
	for (const yes of ['true', 'TRUE', '1', 'on', ' true ', true, 1]) assert.equal(page.evaluateBoolean(yes), true, String(yes));
	for (const no of ['false', '0', 'off', '', 'truely', undefined, null, false]) assert.equal(page.evaluateBoolean(no), false, String(no));
});
test('cookiesEnabled asks the browser', () => {
	assert.equal(page.cookiesEnabled(), true);
	page.navigator.cookieEnabled = false;
	assert.equal(page.cookiesEnabled(), false);
});

test('setupContext turns the menu of a card into menu entries', () => {
	const attached = [];
	const menu = load([], {}, {context: {attach: (target, entries) => attached.push([target, entries])}, clicked: []});
	menu.setupContext([
		{text: 'Forum', icon: 'f', link: 'https://forum'},
		{divider: true},
		{text: 'Install', icon: 'i', action: "clicked.push('install')"},
		{text: 'Nothing'},
	], '#menu');
	const [target, entries] = attached[0];
	assert.equal(target, '#menu');
	assert.deepEqual(plain(entries), [{text: 'Forum', icon: 'f', href: 'https://forum', target: '_blank'}, {divider: true}, {text: 'Install', icon: 'i'}]);
	entries[2].action();
	assert.deepEqual(plain(menu.clicked), ['install']);
	menu.setupContext([], '#empty');
	menu.setupContext(undefined, '#none');
	assert.equal(attached.length, 1, 'An empty menu is not attached');
});

// The real post(), with a server that a test controls.
function server() {
	const spinner = element({visible: false});
	const spinnerPage = load([], {'div.spinner': [spinner], '.sweet-overlay': [element({visible: false})]}, {execURL: '/exec', postCount: 0, alerts: []});
	const sent = [];
	spinnerPage.alert = text => spinnerPage.alerts.push(text);
	spinnerPage.$.post = (url, options) => {
		const request = {url, options};
		sent.push(request);
		const chain = {done(callback) { request.done = callback; return chain; }, fail(callback) { request.fail = callback; return chain; }};
		return chain;
	};
	return {page: spinnerPage, sent, spinner};
}
test('post sends the request, and shows the spinner until every request is done', () => {
	const {page: ui, sent, spinner} = server();
	const results = [];
	ui.realPost({action: 'one'}, result => results.push(result.value));
	ui.realPost({action: 'two'}, result => results.push(result.value));
	assert.deepEqual(plain(sent.map(request => [request.url, request.options.action])), [['/exec', 'one'], ['/exec', 'two']]);
	assert.equal(ui.postCount, 2);
	ui.timers[0].callback();
	assert.equal(spinner.visible, true, 'The spinner shows when it takes a moment');
	sent[1].done({value: 2});
	assert.equal(spinner.visible, true, 'One request is still busy');
	sent[0].done({value: 1});
	assert.equal(spinner.visible, false);
	assert.equal(ui.postCount, 0);
	assert.deepEqual(results, [2, 1]);
});
test('a request without spinner does not count', () => {
	const {page: ui, sent} = server();
	ui.realPost({action: 'quiet', noSpinner: true});
	assert.equal(ui.postCount, 0);
	assert.equal(ui.timers.length, 0);
	sent[0].done({});
	assert.equal(ui.postCount, 0);
});
test('post runs the script in an answer, and an error in it does not stop the rest', () => {
	const {page: ui, sent} = server();
	let called = 0;
	ui.realPost({action: 'one'}, () => called++);
	sent[0].done({script: 'data.fromScript = true;', globalScript: 'throw new Error("broken")'});
	assert.equal(ui.data.fromScript, true);
	assert.equal(called, 1);
	assert.equal(ui.alerts.length, 1);
	assert.match(ui.alerts[0], /broken/);
	assert.equal(ui.postCount, 0);
});
test('post tells the user when the server does not answer', () => {
	const {page: ui, sent} = server();
	ui.realPost({action: 'one'});
	sent[0].fail({});
	assert.match(ui.dialogs[0].title, /failed to communicate/);
	let reloaded = 0;
	let back = 0;
	ui.window = {location: {reload: () => reloaded++}};
	ui.history = {back: () => back++};
	ui.dialogs[0].answer(true);
	ui.dialogs[0].answer(false);
	assert.deepEqual([reloaded, back], [1, 1]);
});
