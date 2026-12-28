// Run with: node tests/test_capture_container_log.cjs
const { assert } = require('./chatty.cjs');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const page = fs.readFileSync(path.join(__dirname,
	'../source/community.applications/usr/local/emhttp/plugins/community.applications/ca_captureInstallLogs.page'), 'utf8');
const script = page.match(/<script>([^]*)<\/script>/)[1];

function open({pathname = '/Apps/AddContainer', broken = false, throws = false} = {}) {
	const posts = [], events = [], removed = [];
	const state = {done: 0}, document = {};
	let load;
	const clone = {find: selector => ({remove() {removed.push(selector);}}), html: () => '<p>log</p>'};
	const body = {
		clone: () => clone,
		find: selector => ({length: selector === "button[onclick*='done()']" ? state.done : assert.fail(selector)}),
	};
	const frame = {on(name, handler) {assert.equal(name, 'load', 'the page waits for the output frame to load'); load = () => handler.call(frame);},
		contents() {if (broken) throw new Error('blocked'); return {find: selector => {assert.equal(selector, 'body', 'the log is read from the body of the frame'); return body;}};}};
	const $ = target => {
		if (typeof target === 'function') return target();
		if (target === '#dockerInstallProgress' || target === frame) return frame;
		if (target === document) return {trigger: name => events.push(name)};
		if (target === '#caInstallLogsHeaderButtonHidden') return {remove: () => events.push('button')};
		return {val: () => 'plex'};
	};
	$.post = (url, data) => {
		if (throws) throw new Error('post');
		const request = {url, data: {...data}};
		posts.push(request);
		return {done(handler) {request.answer = handler;}};
	};
	const done = () => {};
	const context = {$, document, done, caInstallLogsOpenPopup() {}, window: {location: {pathname, search: '?xmlTemplate=default:/tmp/a.xml'}}};
	vm.createContext(context);
	vm.runInContext(script, context);
	assert.equal(context.done, done, 'done of Unraid is left alone');
	return {posts, events, removed, get listens() {return !!load;}, load(buttons) {state.done = buttons; load();}};
}

let tab = open();
tab.load(0);
assert.equal(tab.posts.length, 0, 'the empty iframe of the page, or output that stopped halfway');
tab.load(1);
assert.deepEqual(tab.posts.map(({url, data}) => [url, data]), [['/plugins/community.applications/include/save_container_log.php',
	{html: '<p>log</p>', url: '/Apps/AddContainer?xmlTemplate=default:/tmp/a.xml', name: 'plex'}]], 'the finished log is sent once, with its page address and container name');
assert.deepEqual(tab.removed, ['script, style, link, button'], 'scripts, styles, links and buttons are taken out of the saved log');
tab.posts[0].answer({saved: false});
assert.deepEqual(tab.events, [], 'the buttons stay hidden when the server did not save the log');
tab.posts[0].answer({saved: true});
assert.deepEqual(tab.events, ['button', 'caInstallLogsLogSaved'], 'the buttons are shown');
for (const options of [{broken: true}, {throws: true}]) {
	tab = open(options);
	tab.load(1);
	assert.equal(tab.posts.length, 0, 'errors stay inside');
}
for (const pathname of ['/Docker/UpdateContainer', '/Docker/AddContainer/']) assert.equal(open({pathname}).listens, true, `${pathname} saves the container log`);
for (const pathname of ['/Docker', '/Apps', '/AddContainer/Other']) assert.equal(open({pathname}).listens, false, `${pathname} does not save a container log`);
console.log('PASS: the log of a container is saved when its output ends');
