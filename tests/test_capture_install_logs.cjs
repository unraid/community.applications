// Run with: node tests/test_capture_install_logs.cjs
const { assert } = require('./chatty.cjs');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const page = fs.readFileSync(path.join(__dirname,
	'../source/community.applications/usr/local/emhttp/plugins/community.applications/ca_captureInstallLogs.page'), 'utf8');
const script = page.match(/<script>([^]*)<\/script>/)[1];
assert.match(page, /^Menu='Buttons'\n/, 'the page loads everywhere');
assert.match(page.split('\n---\n')[0], /^Cond="version_compare\(.*,'7\.3\.9999','>'\)"$/m, 'only on Unraid 7.4 and newer, betas included');

function open(pathname, {tasks = [], storage = {}, old = false, popup = true} = {}) {
	const listeners = {}, loads = [], posts = [], updates = [], events = [], shown = [], buttons = [];
	const document = {addEventListener() {}};
	const $ = target => {
		if (target === document) return {trigger: name => events.push(name), on: (name, handler) => {listeners[name] = handler;}};
		if (target === '<link>') return {appendTo: () => buttons.push('styles')};
		if (target === '#caInstallLogsHeaderButtonHidden') return {remove: () => buttons.push('shown')};
		return target();
	};
	$.ajax = options => {
		const chain = {done(fn) {options.ok = fn; return chain;}, fail(fn) {options.failed = fn; return chain;}};
		loads.push(options);
		return chain;
	};
	$.post = (url, data) => {
		const request = {url, data, ids: [...(data.tasks || [])]};
		posts.push(request);
		const chain = {done(fn) {request.ok = fn; return chain;}, fail(fn) {request.failed = fn; return chain;}};
		return chain;
	};
	const context = {
		$, document, foregroundTaskId: null, taskList: tasks, window: {location: {pathname}}, JSON,
		sessionStorage: {getItem: key => storage[key] ?? null, setItem: (key, value) => {storage[key] = value;}},
	};
	context.openDone = data => {shown.push(data); return 'done';};
	context.openError = data => {shown.push(data); return 'error';};
	if (popup) context.caInstallLogsOpenPopup = () => {};
	if (!old) context.onTaskListUpdate = () => {updates.push(1); return 'original';};
	vm.createContext(context);
	vm.runInContext(script, context);
	return {listeners, loads, posts, updates, storage, events, shown, buttons, context, update(list) {context.taskList = list; return context.onTaskListUpdate();}};
}
const running = {id: 'a1', status: 'running'}, done = {id: 'a1', status: 'done'}, error = {id: 'b2', status: 'error'};

let tab = open('/Docker');
assert.equal(tab.update([running]), 'original', 'Unraid still gets every update');
assert.equal(tab.posts.length, 0, 'a running task is not saved');
tab.update([done, error]);
tab.update([done, error]);
assert.equal(tab.updates.length, 3, 'Unraid still handles all three task list updates');
assert.deepEqual(tab.posts.map(post => post.ids), [['a1', 'b2']], 'finished and failed tasks are saved once');
assert.equal(tab.posts[0].url, '/plugins/community.applications/include/save_install_logs.php', 'finished tasks are sent to the script that saves logs');
tab.posts[0].ok({saved: ['a1', 'b2']});

let next = open('/Main', {tasks: [done, error], storage: tab.storage});
assert.equal(next.posts.length, 0, 'the next page does not ask again');
next.update([error, {id: 'c3', status: 'done'}]);
next.posts[0].ok({saved: ['c3']});
assert.deepEqual(JSON.parse(tab.storage.caInstallLogsSavedTasks), {b2: true, c3: true}, 'dismissed tasks are forgotten');

tab = open('/Plugins', {tasks: [done]});
assert.equal(tab.posts.length, 1, 'a task that finished before the page opened is saved');
tab.posts[0].failed();
tab.update([done]);
assert.equal(tab.posts.length, 2, 'a failed request is tried again');

for (const url of ['/Apps', '/Apps/', '/Apps/AddContainer', '/AppsOther', '/Dashboard']) assert.equal(open(url, {tasks: [done]}).posts.length, 1, `a finished task is saved from ${url}`);
assert.equal(open('/Docker', {tasks: [done], old: true}).posts.length, 0, 'nothing happens before Unraid 7.4');

// Without logs a page has no popup. The first saved log gets it, and only then the button.
tab = open('/Main', {tasks: [done], popup: false});
assert.equal(tab.loads.length, 0, 'nothing is loaded before there is a log');
tab.posts[0].ok({saved: ['a1']});
assert.match(tab.loads[0].url, /installLogs\.js/, 'the first saved log loads the popup script');
assert.deepEqual(tab.buttons, [], 'the button waits for the script');
tab.loads[0].failed();
tab.update([done, error]);
tab.posts[1].ok({saved: ['b2']});
assert.equal(tab.loads.length, 2, 'a failed load is tried again with the next log');
tab.loads[1].ok();
assert.deepEqual(tab.buttons, ['styles', 'shown'], 'the button and its styles appear once the script has loaded');

// The task on screen can end before the list says so.
for (const order of [['_DONE_'], ['_ERROR_'], ['_DONE_', '_ERROR_'], ['_ERROR_', '_DONE_']]) {
	tab = open('/Apps');
	tab.context.foregroundTaskId = 'a1';
	tab.context.openDone('progress');
	assert.equal(tab.posts.length, 0, 'output is not the end');
	for (const message of order) assert.equal(tab.context[message === '_DONE_' ? 'openDone' : 'openError'](message), message === '_DONE_' ? 'done' : 'error', `Unraid still gets its own return value for ${message}`);
	tab.update([done]);
	assert.deepEqual(tab.posts.map(post => post.ids), [['a1']], order.join() + ' saves the log exactly once');
	assert.deepEqual(tab.shown, ['progress', ...order], 'Unraid still gets every message');
}
tab.posts[0].ok({saved: []});
assert.deepEqual([tab.events, tab.buttons], [[], []], 'nothing was saved, so the buttons stay hidden');
tab.update([error]);
tab.posts[1].ok({saved: ['b2']});
assert.deepEqual([tab.events, tab.buttons], [['caInstallLogsLogSaved'], ['shown']], 'a saved log shows the header button and tells CA');
tab = open('/Apps');
tab.context.openDone('_DONE_');
assert.equal(tab.posts.length, 0, 'without a task there is nothing to save');
console.log('PASS: every page saves each finished task once');

// A task that was still running, or could not be written, is asked for again.
tab = open('/Main');
tab.context.foregroundTaskId = 'a1';
tab.context.openDone('_DONE_');
tab.update([done]);
assert.equal(tab.posts.length, 1, 'the first request is still waiting');
tab.posts[0].ok({saved: [], pending: ['a1']});
assert.equal(tab.posts.length, 2, 'its end was listed meanwhile');
tab.posts[1].ok({saved: [], pending: ['a1']});
assert.equal(tab.posts.length, 2, 'not over and over');
assert.deepEqual(JSON.parse(tab.storage.caInstallLogsSavedTasks), {}, 'the next page asks too');
tab.update([done]);
tab.posts[2].ok({saved: ['a1'], pending: []});
tab.update([done]);
assert.equal(tab.posts.length, 3, 'until it is saved');
tab = open('/Main', {tasks: [done]});
tab.posts[0].ok({saved: [], pending: []});
tab.update([done]);
assert.equal(tab.posts.length, 1, 'a task that is too old is left alone');

// The tab is reported when this page starts a task.
const endpoint = '/plugins/dynamix/include/TaskCommand.php';
const create = 'csrf_token=x&action=create&type=plugins&cmd=plugin';
for (const [url, tabName] of [['/Plugins', 'Plugins'], ['/Apps/AddContainer', 'Apps'], ['/Docker/', 'Docker']]) {
	tab = open(url);
	tab.listeners.ajaxSuccess({}, {responseJSON: {id: 'a1', status: 'running'}}, {url: endpoint, data: create});
	assert.deepEqual(tab.posts.map(post => ({...post.data})), [{started: 'a1', tab: tabName}], `a task started on ${url} is reported with its tab`);
}
tab = open('/Plugins');
for (const [response, settings] of [
	[{id: 'a1'}, {url: endpoint, data: 'action=abort&id=a1'}],
	[{id: 'a1'}, {url: '/other.php', data: create}],
	[{error: 'invalid'}, {url: endpoint, data: create}],
	[undefined, {url: endpoint, data: create}],
	[{id: 'a1'}, {}],
	[{id: 'a1'}, undefined],
]) tab.listeners.ajaxSuccess({}, {responseJSON: response}, settings);
assert.equal(tab.posts.length, 0, 'other requests and failed starts report nothing');
console.log('PASS: the tab is reported when a task starts');

// Nothing of ours may stop Unraid, whatever breaks.
const breaks = {
	'the request throws': tab => {tab.context.$.post = () => {throw new Error('post');};},
	'the list is not a list': tab => {tab.context.taskList = null;},
	'an entry is empty': tab => {tab.context.taskList = [null];},
};
for (const [name, breakIt] of Object.entries(breaks)) {
	tab = open('/Docker');
	tab.context.foregroundTaskId = 'a1';
	tab.context.taskList = [done];
	breakIt(tab);
	assert.equal(tab.context.onTaskListUpdate(), 'original', `${name}: Unraid still updates its task list`);
	assert.equal(tab.context.openDone('_DONE_'), 'done', `${name}: Unraid still gets the done message`);
	assert.equal(tab.context.openError('_ERROR_'), 'error', `${name}: Unraid still gets the error message`);
	assert.deepEqual([tab.updates.length, tab.shown], [1, ['_DONE_', '_ERROR_']], name + ': each original runs once');
}
tab = open('/Docker', {tasks: [null], storage: {caInstallLogsSavedTasks: '{broken'}});
assert.equal(tab.context.openDone('x'), 'done', 'bad data while loading');
tab = open('/Docker', {tasks: [done]});
tab.context.taskList = null;
tab.posts[0].ok({saved: ['a1']});
assert.deepEqual(tab.events, ['caInstallLogsLogSaved'], 'a broken list does not hide the button');
for (const missing of [{}, {$: undefined}, {$: () => {throw new Error('jQuery');}}]) vm.runInNewContext(script, missing);
const unraid = {$: ready => ready(), window: {location: {pathname: '/Docker'}}, taskList: [], foregroundTaskId: null, onTaskListUpdate() {throw new Error('from Unraid');}};
unraid.$.post = () => {throw new Error('post');};
vm.runInNewContext(script, unraid);
assert.throws(() => unraid.onTaskListUpdate(), /from Unraid/, 'errors of Unraid itself are not hidden');
console.log('PASS: errors in this page never stop Unraid');
