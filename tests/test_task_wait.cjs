// Run with: node tests/test_task_wait.cjs
// The window of a queued task names the task it waits for, and can cancel it.
const { assert } = require('./chatty.cjs');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const { tasksSource } = require('./load_tasks.cjs');
const page = fs.readFileSync(path.join(__dirname,
	'../source/community.applications/usr/local/emhttp/plugins/community.applications/Apps.page'), 'utf8');
const start = page.indexOf('window.onTaskListChanged = caTaskListChanged;');
const end = page.indexOf('// Install Logs are only available', start);
assert.ok(start > 0 && end > start, 'the code for queued tasks is found in Apps.page');

let ajaxComplete, status, strip, requests, serverTasks, events, listFails, abortFails, onActionCentre;
const element = html => ({
	html, value: '', handlers: {},
	text(value) { this.value = value; return this; },
	append(text, cancel) { this.content = {text: text.value, cancel}; return this; },
	on(name, handler) { this.handlers[name] = handler; return this; },
});
const $ = selector => {
	if (selector === context.document) return {
		ajaxError() {},
		ajaxComplete(handler) { ajaxComplete = handler; },
	};
	if (typeof selector === 'object') return {on() {}, off() {}}; // the window
	if (selector.startsWith('<')) return element(selector);
	if (selector === 'body') return {toggleClass() {}, hasClass: () => false};
	if (selector === '.sweet-alert:visible') return {length: 0};
	if (selector === '#pluginProgressTitle') return {html(value) { status = value; }, hasClass: () => true};
	if (selector === '#swaltext') return {length: 1, before(box) { strip = box.content; }};
	if (selector === '.caTaskWait') return {remove() { strip = undefined; }};
	if (selector === '.sweet-alert .nchan-close') return {remove() {}};
	if (selector === '.caTaskWaitCancel') return {hide() { events.push('hide cancel'); }};
	throw new Error('Unexpected selector ' + selector);
};
$.trim = value => String(value).trim();
$.getJSON = (url, options, success) => {
	requests.push(options.action);
	if (success && !listFails) success(serverTasks);
	const chain = {
		done(fn) { if (!listFails) fn(serverTasks); return chain; },
		fail(fn) { if (listFails) fn(); return chain; },
	};
	return chain;
};
$.post = (url, options) => {
	requests.push(url.split('/').pop() + ' ' + options.id);
	const chain = {
		done(fn) { if (!abortFails) fn({canceled: serverTasks.some(task => task.id === options.id && task.status === 'queued')}); return chain; },
		fail(fn) { if (abortFails) fn(); return chain; },
	};
	return chain;
};
const context = {
	$, document: {}, TASK_ENDPOINT: '/TaskCommand.php', execURL: 'exec.php', data: {},
	taskList: [], foregroundTaskId: null, foregroundTask() {}, URLSearchParams, caSessGet: () => null, caSessSet() {}, caSessRemove() {}, caToast() {},
	taskById: id => context.taskList.find(task => task.id === id) || null,
	tr: text => text, sprintf: (text, value) => text.replace('%s', value),
	restoreSweetAlertConfirm: () => events.push('restore'),
	minimizeForegroundTask: () => { events.push('close'); context.foregroundTaskId = null; },
	enableSearch: () => events.push('search'),
	setupActionCentre: () => events.push('count updates'),
	caOnActionCentre: () => onActionCentre,
	actionCentre: () => events.push('action centre'),
	refreshDisplay: () => events.push('refresh'),
	caRefreshInstalledMenuStates() {},
	post: (options, callback) => { requests.push(options.action + ' ' + options.plugin); callback(); },
};
context.window = context;
vm.createContext(context);
vm.runInContext(tasksSource + page.slice(start, end), context);

const os = {id: 'a1', type: 'plugins', title: 'Update <b>OS</b>', status: 'running'};
const docker = {id: 'd1', type: 'docker', title: 'Update Container', status: 'running'};
const mine = {id: 'b2', type: 'plugins', title: 'Install Plugin', status: 'queued'};
function reset(...tasks) {
	status = strip = undefined; requests = []; events = [];
	listFails = abortFails = onActionCentre = false;
	context.taskList = tasks.map(task => ({...task}));
	serverTasks = context.taskList;
	context.foregroundTaskId = 'b2';
	context.caTasks = [{id: 'b2', type: 'plugins', title: 'Install Plugin', apps: [], func: 'actionCentre'}];
}
const created = () => ajaxComplete({}, {status: 200, responseJSON: {id: 'b2'}},
	{url: '/plugins/dynamix/include/TaskCommand.php', data: 'action=create&type=plugins'});

reset(docker, os, mine);
created();
assert.equal(strip.text, 'Waiting for "Update <b>OS</b>" to finish', 'a queued task names the running task of its own type, as plain text');
assert.equal(strip.cancel.value, 'Cancel', 'a queued task can be canceled');

assert.ok(status.endsWith(' Waiting'), 'the status no longer says In Progress');

reset(docker, mine);
created();
assert.equal(strip.text, 'Waiting to start', 'a queued task with nothing ahead of it does not name a task of another type');

reset({...os, status: 'aborting'}, mine);
created();
assert.equal(strip.text, 'Waiting for "Update <b>OS</b>" to finish', 'a task that is being stopped still holds up the queue');

reset({...mine, status: 'running'});
created();
assert.equal(strip, undefined, 'a task that started right away keeps the text of Unraid');

reset({...os, status: 'done'}, {...os, id: 'a3', title: 'Second'}, mine);
context.onTaskListChanged();
assert.equal(strip.text, 'Waiting for "Second" to finish', 'the name changes when the next task runs first');
status = undefined;
context.taskList = [{...mine, status: 'running'}];
context.onTaskListChanged();
assert.equal(strip, undefined, 'the message is removed once the task runs, so the log can be read');
assert.equal(status, undefined, 'the status of Unraid stays once the task runs');
context.foregroundTaskId = null;
context.onTaskListChanged();
assert.equal(strip, undefined, 'nothing happens without an open task window');

// Cancel.
reset(os, mine);
created();
strip.cancel.handlers.click();
assert.deepEqual(requests, ['cancel_task.php b2'], 'Cancel uses the request that only cancels a waiting task');

reset(os, mine);
created();
serverTasks = [{...mine, status: 'running'}];
strip.cancel.handlers.click();
assert.ok(! requests.some(request => request.startsWith('TaskCommand.php')), 'Cancel never uses the abort of Unraid, which stops a task that has started by then');

for (const failure of ['fails', 'cancels nothing']) {
	reset(os, mine);
	created();
	const first = strip.cancel;
	if (failure === 'fails') abortFails = true; else serverTasks = [os];
	first.handlers.click();
	assert.ok(strip.cancel !== first, `Cancel comes back when the request ${failure}`);
}

// The canceled task disappears from the list.
const gone = () => {
	context.taskList = serverTasks = [os];
	context.onTaskListChanged();
};
reset(os, mine);
context.caTasks[0].batch = {pluginCount: 2, plugin: 'https://a/one.plg*https://a/two.plg*'};
gone();
assert.deepEqual(events, ['restore', 'close', 'search', 'count updates', 'refresh'], 'the window closes and the view is refreshed');
assert.ok(requests.includes('clearMultiPluginPending https://a/one.plg*https://a/two.plg'), 'plugins of a canceled bulk install are no longer pending');
assert.equal(context.caTasks.length, 0, 'a canceled task is forgotten, so the rest of its batch does not run');

reset(os, mine);
onActionCentre = true;
gone();
assert.equal(events.at(-1), 'action centre', 'on the Action Centre its list is loaded again');
assert.deepEqual(requests, ['list'], 'without a bulk install no pending files are cleared');

reset(os, mine);
context.taskList = [os];
serverTasks = [os, mine];
context.onTaskListChanged();
assert.deepEqual(events, [], 'an old list from before the task was made does not close the window');
console.log('PASS: a queued task says what it waits for and can be canceled');
