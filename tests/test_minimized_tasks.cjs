// Run with: node tests/test_minimized_tasks.cjs
// Tasks that end while their window is minimized, and tasks that involve the same app. Unraid 7.4 and newer.
const { assert } = require('./chatty.cjs');
const { tasksSource, tasksReady } = require('./load_tasks.cjs');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const page = fs.readFileSync(path.join(__dirname,
	'../source/community.applications/usr/local/emhttp/plugins/community.applications/Apps.page'), 'utf8');
const pick = name => page.match(new RegExp(`^function ${name}\\([^]*?^}`, 'm'))[0]
	.replace(/<\?tr\((["'])([^]*?)\1\);?\?>/g, '$2');
const steps = ['ca_openPlugin', 'ca_openDocker', 'caPrepareTaskWindow', 'installMultiPlugins', 'verifyMultiInstall',
	'multiUpdatePlugins', 'multiUninstallPlugins', 'caUninstallPlugins', 'caUninstallDockerCommand', 'caTaskEndedInWindow', 'caCarriesOnAfterError'].map(pick).join('\n');
/* What the page does with every answer about a task, and with a click on the minimize button. */
const answers = page.match(/^\$\(document\)\.ajaxComplete\([^]*?^}\);/m)[0];
const clicks = fs.readFileSync(path.join(__dirname,
	'../source/community.applications/usr/local/emhttp/plugins/community.applications/javascript/clickHandlers.js'), 'utf8')
	.match(/^\t\$\("body"\)\.on\("click", "\.nchan-close", function\(\) \{(.*\}\);$|\n[^]*?^\t\}\);)/mg);
assert.equal(clicks.length, 2, 'both handlers of the minimize button are found');

/* A page with CA on it, a server that keeps the tasks, and the parts of Unraid that CA works with. */
function openPage(storage = {}, server = {tasks: [], nextId: 1}, tabs = null) {
	const h = {delays: [], log: [], toasts: [], dialogs: [], timers: [], unload: null, body: new Set(), menu: 'action_centre', dialogOpen: false,
		logSaved: true, logFailed: false, sidebar: false, minimizeRemoved: false, clicks: [], missing: [], storage, server, ready: null, created: null, dismissed: []};
	const chain = (value, fail) => { const c = {done(fn) { if (!fail) fn(value); return c; }, fail(fn) { if (fail) fn(); return c; }}; return c; };
	const node = selector => {
		const el = {
			length: selector === '.sweet-alert:visible' ? Number(h.dialogOpen) : selector === '.sidenavShow' ? Number(h.sidebar) : 1,
			map(fn) { return {get: () => [fn.call(selector)]}; },
			find: () => h.closable ? [{click() { h.log.push('minimize'); ctx.taskModalClosing = h.closing; }}] : [],
			data: () => h.menu, val: () => '', html() {}, hide() {}, remove() { if (selector === '.sweet-alert .nchan-close') h.minimizeRemoved = true; return el; }, before() {}, append: () => el, text: () => el, on: () => el, off: () => el,
			hasClass: name => selector === 'body' ? h.body.has(name) : true,
			addClass(name) { h.body.add(name); return el; }, removeClass(name) { h.body.delete(name); return el; },
			toggleClass(name, on) { h.body[on ? 'add' : 'delete'](name); return el; },
		};
		if (selector === 'body') el.on = (name, target, fn) => { h.clicks.push(fn); return el; };
		if (selector === ctx.document) return {ajaxComplete(fn) { h.answer200 = fn; }};
		if (typeof selector === 'object') { // the window
			el.on = (name, fn) => { h.unload = fn; return el; }; el.off = () => { h.unload = null; return el; }; }
		return el;
	};
	const $ = selector => typeof selector === 'function' ? (h.ready = selector) : node(selector);
	Object.assign($, {
		trim: text => String(text).trim(), extend: Object.assign,
		getJSON(url, options, callback) { if (callback) callback(copy(server.tasks)); return chain(copy(server.tasks)); },
		post(url, request) {
			if (request.action === 'create') create(request);
			if (h.logAnswer && url.endsWith('save_install_logs.php')) { const answer = h.logAnswer(request); return typeof answer === 'function' ? answer() : chain(answer, !answer); }
			return chain(url.endsWith('save_install_logs.php') ? {saved: h.logSaved ? request.tasks : [], pending: [], failed: h.logFailed && request.result ? request.tasks : []} : {});
		},
	});
	const copy = tasks => tasks.map(task => ({...task}));
	function create(request) {
		const cmd = decodeURIComponent(request.cmd);
		const busy = server.tasks.some(task => task.type === request.type && task.status === 'running');
		const task = {id: `t${server.nextId}`, created: server.nextId++, type: request.type, cmd, title: decodeURIComponent(request.title), plg: request.plg, func: request.func, status: busy ? 'queued' : 'running'};
		server.tasks.push(task);
		ctx.taskList = copy(server.tasks);
		h.created = task;
		if (request.window) ctx.foregroundTask(task.id);
		h.reply('', new URLSearchParams({action: 'create', cmd: encodeURIComponent(cmd)}).toString(), {status: 200, responseJSON: {id: task.id}});
	}
	const open = type => (cmd, title, plg, func) => create({type, cmd: encodeURIComponent(cmd), title: encodeURIComponent(title), plg, func, window: true});
	const ctx = {
		$, URLSearchParams, document: {}, data: {}, TASK_ENDPOINT: 'tasks', caTaskStartDelay: 250, donePending: null, caInstallBatch: null, caHasInstallLogs: true,
		caMultiPluginUpdate: {}, taskList: [], foregroundTaskId: null,
		taskById: id => ctx.taskList.find(task => task.id === id) || null,
		foregroundTask(id) { ctx.foregroundTaskId = id; h.log.push('window ' + ctx.taskById(id).title); },
		fireTaskCallback(task) { h.log.push('Unraid callback ' + task.title); },
		minimizeForegroundTask() { ctx.foregroundTaskId = null; },
		dismissTask(id) { h.dismissed.push(id); server.tasks = server.tasks.filter(task => task.id !== id); },
		openDocker: open('docker'), openPlugin: open('plugins'),
		caSessGet: key => storage[key] ?? null, caSessSet(key, value) { storage[key] = value; }, caSessRemove(key) { delete storage[key]; },
		tr: text => text, sprintf: (text, value) => text.replace('%s', value), makePlural: (text, count) => count === 1 ? text : text + 's',
		overrideSweetAlertConfirm() { h.body.add('ca_done_override'); }, restoreSweetAlertConfirm() { h.body.delete('ca_done_override'); },
		swal(options, callback) { h.dialogs.push(options); h.answer = callback; },
		setTimeout(fn, delay) { h.timers.push(fn); h.delays.push(delay); }, enableSearch() { h.searchable = true; }, hidePluginPending() {},
		caOnActionCentre: () => h.menu === 'action_centre', caPreviousAppsSection: () => '',
		post(options, callback) {
			if (options.action === 'verifyMultiInstall') callback({missing: h.missing});
			else { h.log.push(options.action + (options.plugin ? ' ' + options.plugin : '')); if (callback) callback({}); }
			return {fail() {}};
		},
	};
	for (const name of ['actionCentre', 'refreshDisplay', 'OpenSidebarAndRefreshDisplay', 'postUninstallPlugin', 'postUninstallDocker', 'previousApps', 'caInstallFailed'])
		ctx[name] = () => h.log.push('page: ' + name);
	ctx.setupActionCentre = () => h.log.push('menu');
	ctx.caRefreshInstalledMenuStates = () => {};
	ctx.window = ctx;
	/* Every other open tab gets a message, a little later. */
	if (tabs) ctx.BroadcastChannel = class {
		constructor() { tabs.push(this); }
		postMessage(data) { for (const tab of tabs) if (tab !== this) tabs.sent.push(() => tab.onmessage({data: JSON.parse(JSON.stringify(data))})); }
	};
	vm.createContext(ctx);
	vm.runInContext([tasksSource + tasksReady, steps, answers, ...clicks].join('\n'), ctx);
	h.reply = (query, data, xhr) => h.answer200({}, xhr, {url: '/plugins/dynamix/include/TaskCommand.php' + query, data});
	h.logs = ctx.caShowLogsOfToast;
	ctx.caShowInstallLogs = () => h.log.push('install logs');
	ctx.caToast = (title, text, error = false, logs = error) => h.toasts.push(error ? `ERROR ${title}${logs ? '' : ' (no log)'}` : title);
	h.ready();
	h.ctx = ctx;
	h.flush = () => { while (h.timers.length) h.timers.shift()(); };
	h.start = (kind, ...args) => { ctx.overrideSweetAlertConfirm(); ctx['ca_open' + kind](...args); h.flush(); return h.created; };
	h.minimize = () => { ctx.minimizeForegroundTask(); h.clicks.forEach(click => click()); };
	/* Unraid's onTaskListUpdate(): first the callbacks of tasks without a window, then the page. */
	h.update = () => {
		const before = ctx.taskList;
		ctx.taskList = copy(server.tasks);
		for (const task of ctx.taskList) {
			const old = before.find(other => other.id === task.id);
			if (old && old.status !== task.status && /done|error/.test(task.status) && ctx.foregroundTaskId !== task.id) ctx.fireTaskCallback(task);
		}
		ctx.caTaskListChanged();
	};
	h.end = (id, status = 'done', extra = {}) => {
		const task = server.tasks.find(other => other.id === id);
		Object.assign(task, {status}, extra);
		const next = server.tasks.find(other => other.type === task.type && other.status === 'queued');
		if (next) next.status = 'running';
		h.log.length = 0;
		h.update();
		h.flush();
	};
	/* The window of an ended task closes. */
	h.close = id => {
		const task = ctx.caTaskRecord(id);
		if (task) task.inWindow = true;
		ctx.foregroundTaskId = null;
		ctx.fireTaskCallback(ctx.taskById(id));
		ctx.dismissTask(id);
		h.flush();
	};
	return h;
}

// The callback of a minimized task.
{
	const h = openPage();
	const task = h.start('Plugin', 'plugin update one.plg', 'Update Plugin', '', 'actionCentre');
	h.minimize();
	assert.ok(h.body.has('caTasksMinimized'), 'the list of Unraid is on screen while a task is minimized');
	assert.ok(!h.body.has('ca_done_override'), 'other windows keep their button while a task is minimized');
	h.end(task.id);
	assert.deepEqual(h.toasts, ['Update Plugin finished'], 'a message says that the minimized task has finished');
	assert.deepEqual(h.log, ['page: actionCentre'], 'on the same view the callback of the task runs, once');
	assert.deepEqual(h.dismissed, [task.id], 'a finished task is dismissed');
	assert.ok(!h.body.has('caTasksMinimized'), 'the list of Unraid goes away with the last task');
}
for (const [what, change, path = ''] of [
	['the user opened another category', h => { h.menu = 'plugins'; }],
	['the user searched for something', h => { h.ctx.data.committedSearchFilter = 'plex'; }],
	['the user opened the sidebar of an app', h => { h.ctx.data.sidebarapppath = '/plex'; }],
	['the user checked an app', h => { h.ctx.data.selected = '{"docker":["plex"]}'; }],
	['a dialog is open', h => { h.dialogOpen = true; }],
	['the settings are open', h => { h.sidebar = true; }],
	['the settings are open after an install from the sidebar of an app', h => { h.sidebar = true; }, '/plex'],
]) {
	const h = openPage();
	h.ctx.data.sidebarapppath = path;
	const task = h.start('Plugin', 'plugin update one.plg', 'Update Plugin', '', 'actionCentre');
	h.minimize();
	change(h);
	h.end(task.id);
	assert.deepEqual([h.log, h.toasts], [['menu'], ['Update Plugin finished']], `the page is left alone when ${what}`);
}
{
	const h = openPage();
	const task = h.start('Plugin', 'plugin update one.plg', 'Update Plugin', '', 'actionCentre');
	h.minimize();
	h.end(task.id, 'error');
	assert.deepEqual([h.toasts, h.dismissed], [['ERROR Update Plugin failed'], [task.id]], 'a failed task says so and is dismissed too');
	assert.ok(!h.body.has('caTasksMinimized'), 'and the list of Unraid goes away');
	h.update();
	assert.equal(h.toasts.length, 1, 'a failure is reported once');
	assert.equal(h.ctx.caTasks.length, 0, 'nothing is left of it');
}
for (const status of ['done', 'error']) {
	const h = openPage();
	h.logSaved = false;
	const task = h.start('Plugin', 'plugin update one.plg', 'Update Plugin', '', 'actionCentre');
	h.minimize();
	h.end(task.id, status);
	assert.deepEqual(h.dismissed, [], `a task that ended with "${status}" stays when its log could not be saved`);
	/* Opening it plays its log again, which reports the end once more. */
	h.ctx.foregroundTask(task.id);
	h.log.length = 0;
	h.close(task.id);
	assert.deepEqual(h.log, [], 'closing its window does not run its callback again');
}

// A task that ends in its window works as before.
{
	const h = openPage();
	const task = h.start('Plugin', 'plugin update one.plg', 'Update Plugin', '', 'actionCentre');
	h.server.tasks[0].status = 'done';
	h.update();
	h.log.length = 0;
	h.close(task.id);
	assert.deepEqual([h.log, h.toasts], [['page: actionCentre'], []], 'closing the window runs the callback without a message');
	h.minimize();
	const again = h.start('Plugin', 'plugin update two.plg', 'Update Plugin', '', 'actionCentre');
	h.minimize();
	h.ctx.foregroundTask(again.id);
	assert.ok(h.body.has('ca_done_override'), 'a reopened window still closes itself');
}
{
	const h = openPage();
	h.server.tasks.push({id: 'os', type: 'plugins', cmd: 'plugin check', title: 'OS', status: 'running'});
	h.update();
	h.end('os');
	assert.deepEqual([h.log, h.toasts], [['Unraid callback OS'], []], 'a task of another page is left to Unraid');
}

// Bulk install: containers, then plugins.
const install = () => ({plugin: 'https://a/one.plg*https://a/two.plg*', pluginCount: 2, pluginArray: [['one', 'https://a/one.plg'], ['two', 'https://a/two.plg']],
	expected: {docker: ['plex'], plugin: ['https://a/one.plg', 'https://a/two.plg']}});
const startInstall = h => {
	const batch = install();
	return h.start('Docker', 'update_container plex ca_docker_run_override', 'Install Application', '', 'installMultiPlugins', 0, 0, {batch, next: 'multiplugin install ' + batch.plugin});
};
for (const moved of [false, true]) {
	const h = openPage();
	const docker = startInstall(h);
	assert.ok(h.unload, 'the browser asks before the page is left while plugins still have to follow');
	h.minimize();
	if (moved) h.menu = 'plugins';
	h.end(docker.id);
	const plugins = h.created;
	assert.equal(plugins.cmd, 'multiplugin install https://a/one.plg*https://a/two.plg*', 'the plugins follow the containers');
	assert.ok(!h.log.some(line => line.startsWith('window')), 'the second task does not open a window');
	assert.equal(h.unload, null, 'the page can be left once nothing follows');
	h.end(plugins.id);
	assert.deepEqual(h.log, moved ? ['menu'] : ['page: previousApps'], moved ? 'the page is left alone when the user went somewhere else' : 'the list is refreshed on the same view');
	assert.deepEqual([h.dialogs.length, h.toasts.length], [0, 2], 'each task has one message and nothing else pops up');
	assert.equal(h.ctx.caTasks.length, 0, 'nothing is left of the batch');
}
{
	const h = openPage();
	const docker = startInstall(h);
	h.minimize();
	h.menu = 'plugins';
	h.missing = ['two.plg'];
	h.end(docker.id);
	h.end(h.created.id);
	assert.equal(h.toasts.at(-1), 'ERROR Some applications did not install', 'missing apps are reported in a message');
	assert.equal(h.dialogs.length, 0, 'no dialog interrupts the user on another view');
}
{
	const h = openPage();
	const docker = startInstall(h);
	h.minimize();
	h.end(docker.id, 'error', {abort_requested: 5});
	assert.equal(h.created.id, docker.id, 'stopping the containers also stops the plugins that would follow');
	assert.deepEqual(h.dismissed, [docker.id], 'a stopped task is dismissed');
	assert.deepEqual(h.toasts, ['ERROR Install Application was stopped'], 'the message says that the task was stopped');
}

// A plugin step that is refused never ran, so it has no log.
{
	const h = openPage();
	const docker = startInstall(h);
	h.minimize();
	h.server.tasks.push({id: 'os', type: 'plugins', cmd: 'plugin update two.plg', title: 'OS', status: 'running'});
	h.end(docker.id);
	assert.equal(h.toasts.at(-1), 'ERROR Installing: one, two (no log)', 'a task that never started does not lead to the Install Logs');
	assert.deepEqual(h.server.tasks.map(task => task.id), ['os'], 'and it is not queued');
}

// A click on the message of a failed task.
for (const [what, open, closable, opens, closing] of [
	['nothing else is open', false, false, true], ['a task window is open', true, true, true, true], ['a window is open that closes at once', true, true, true, false],
	['a question is open', true, false, false],
]) {
	const h = openPage();
	h.dialogOpen = open;
	h.closable = closable;
	h.closing = closing;
	h.ctx.taskModalCloseQueue = [];
	assert.equal(h.logs(), opens, `the message ${opens ? 'goes away' : 'stays'} when ${what}`);
	h.flush();
	if (closing) assert.deepEqual(h.log, ['minimize'], 'the logs wait until Unraid has cleaned up the closed window');
	h.ctx.taskModalCloseQueue.forEach(show => show());
	assert.deepEqual(h.log, [...(closable ? ['minimize'] : []), ...(opens ? ['install logs'] : [])], `what a click does when ${what}`);
}

// Two batches at once keep their own lists.
{
	const h = openPage();
	const first = startInstall(h);
	h.minimize();
	const second = h.start('Docker', 'update_container sonarr', 'Update Application', '', 'multiUpdatePlugins', 0, 0, {batch: {update: '/x/three.plg*'}, next: 'multiplugin update /x/three.plg*'});
	assert.equal(second.status, 'queued', 'a second task of the same type is queued');
	h.minimize();
	h.end(first.id);
	assert.equal(h.created.cmd, 'multiplugin install https://a/one.plg*https://a/two.plg*', 'the first batch goes on with its own plugins');
	h.end(second.id);
	assert.equal(h.created.cmd, 'multiplugin update /x/three.plg*', 'the second batch goes on with its own plugins');
}
{
	const h = openPage();
	const batch = encodeURIComponent(JSON.stringify({docker: ['old'], plugins: ['one.plg']}));
	const docker = h.start('Docker', 'uninstallDocker.php old nchan', 'Uninstall Application', batch, 'multiUninstallPlugins', 0, 0, {next: 'multiplugin remove one.plg'});
	h.minimize();
	h.missing = ['old'];
	h.end(docker.id);
	assert.equal(h.created.cmd, 'multiplugin remove one.plg', 'the plugins are uninstalled after their containers');
}

// Conflicts.
const apps = openPage().ctx.caTaskApps;
for (const [type, cmd, expected] of [
	['docker', 'update_container plex*sonarr ca_docker_run_override', ['docker:plex', 'docker:sonarr']],
	['docker', 'update_container my%2Dapp', ['docker:my-app']],
	['docker', 'uninstallDocker.php plex sonarr nchan', ['docker:plex', 'docker:sonarr']],
	['plugins', 'downloadPlugin plugin install https://ca.unraid.net/dl/https://a/one.plg', ['plugin:one.plg']],
	['plugins', 'plugin update unRAIDServer.plg', ['plugin:unRAIDServer.plg']],
	['plugins', "plugin 'remove' 'a.b.plg'", ['plugin:a.b.plg']], ['plugins', 'multiplugin "update" "one.plg*two.plg"', ['plugin:one.plg', 'plugin:two.plg']],
	['plugins', 'multiplugin remove one.plg*nl_NL', ['plugin:one.plg', 'language:nl_NL']],
	['plugins', 'language install https://a/lang-nl_NL.xml', ['language:nl_NL']],
	['plugins', 'plugin checkall', []], ['plugins', 'newperms /mnt/user/plex', []], ['vmaction', 'clone plex', []],
]) assert.deepEqual([...apps(type, cmd)], expected, `the apps in "${cmd}"`);

for (const [what, running, cmd, app] of [
	['a container that is being updated on the Docker page', {type: 'docker', cmd: 'update_container plex*sonarr', title: 'Updating all Containers'}, 'uninstallDocker.php sonarr nchan', 'sonarr'],
	['a container in a task that still waits', {type: 'docker', cmd: 'update_container plex', title: 'Update', status: 'queued'}, 'update_container plex', 'plex'],
]) {
	const h = openPage();
	h.server.tasks.push({id: 'os', status: 'running', ...running});
	h.start('Docker', cmd, 'New Task', '', 'refreshDisplay');
	assert.equal(h.server.tasks.length, 1, `${what} is not queued again`);
	assert.ok(h.dialogs[0].text.includes(app) && h.dialogs[0].text.includes(running.title), 'the message names the app and the other task');
	assert.ok(!h.body.has('ca_done_override'), 'the message has its button');
	h.answer();
	assert.equal(h.ctx.caTasks.length, 0, 'a refused task leaves nothing behind');
}
{
	const h = openPage();
	h.server.tasks.push({id: 'os', type: 'docker', status: 'done', cmd: 'update_container plex', title: 'Update'});
	h.start('Docker', 'update_container plex', 'New Task', '', 'refreshDisplay');
	assert.equal(h.dialogs.length, 0, 'a task that is over does not block its apps');
}
{
	const h = openPage();
	startInstall(h);
	h.minimize();
	h.start('Plugin', 'plugin remove two.plg', 'Uninstall Plugin', '', 'postUninstallPlugin');
	assert.equal(h.server.tasks.length, 1, 'a plugin that a running batch still has to install is refused too');
	assert.ok(h.dialogs[0].text.includes('Install Application'), 'the message names the batch');
	h.log.length = 0;
	h.start('Plugin', 'multiplugin install https://a/two.plg*https://a/nine.plg*', 'Install', '', 'verifyMultiInstall', 0, 0, {batch: {plugin: 'https://a/two.plg*https://a/nine.plg*', pluginCount: 2}});
	h.answer();
	assert.ok(h.log.includes('clearMultiPluginPending https://a/nine.plg'), 'only plugins that no other task needs lose their mark');
}

// A reload keeps the tasks.
{
	const storage = {}, before = openPage(storage);
	const docker = startInstall(before);
	before.minimize();
	const after = openPage(storage, before.server);
	after.update();
	assert.ok(after.body.has('caTasksMinimized'), 'a running task is still known after a reload');
	after.end(docker.id);
	assert.equal(after.created.cmd, 'multiplugin install https://a/one.plg*https://a/two.plg*', 'its plugins still follow');
	after.end(after.created.id);
	assert.deepEqual(after.log, ['menu'], 'and the page is left alone');
	assert.equal(Object.keys(storage).length, 0, 'nothing stays in the storage');
}
{
	const storage = {}, before = openPage(storage);
	const task = before.start('Plugin', 'plugin update one.plg', 'Update Plugin', '', 'actionCentre');
	before.minimize();
	before.server.tasks[0].status = 'done';
	const after = openPage(storage, before.server);
	after.update();
	after.flush();
	assert.deepEqual([after.toasts, after.dismissed], [['Update Plugin finished'], [task.id]], 'a task that finished while another page was open is reported on return');
}
// The log can be saved after the next task of the batch has started.
{
	const h = openPage();
	const docker = startInstall(h);
	h.minimize();
	let answer;
	h.logAnswer = () => () => { const later = {done(fn) { answer = fn; return later; }, fail: () => later}; return later; };
	h.end(docker.id);
	assert.ok(h.created.cmd.startsWith('multiplugin install'), 'the plugins have started');
	answer({saved: [docker.id], pending: [], failed: []});
	assert.deepEqual(h.toasts, ['Install Application finished'], 'the message still names the task that ended');
}
// Nothing is called finished before its log was checked.
for (const [what, answers, toasts, dismissed] of [
	['the log is complete a little later', ['pending', 'pending', 'saved'], ['Update Plugin finished'], true],
	['the log shows a failure a little later', ['pending', 'failed'], ['ERROR Update Plugin failed'], true],
	['a request fails', [null, 'failed'], ['ERROR Update Plugin failed'], true],
	['the log is never complete', Array(9).fill('pending'), ['ERROR Update Plugin ended, but its log could not be checked'], false],
	['every request fails', Array(9).fill(null), ['ERROR Update Plugin ended, but its log could not be checked'], false],
	['the log is gone', ['gone', 'saved'], ['ERROR Update Plugin ended, but its log could not be checked'], false],
]) {
	const h = openPage();
	const task = h.start('Plugin', 'plugin update one.plg', 'Update Plugin', '', 'actionCentre');
	h.minimize();
	h.logAnswer = () => {
		assert.deepEqual(h.toasts, [], `${what}: nothing is reported before that`);
		const answer = answers.shift();
		return answer && {saved: /saved|failed/.test(answer) ? [task.id] : [], pending: answer === 'pending' ? [task.id] : [], failed: answer === 'failed' ? [task.id] : []};
	};
	h.end(task.id);
	assert.deepEqual([h.toasts, h.dismissed], [toasts, dismissed ? [task.id] : []], what);
	if (what === 'the log is never complete') assert.deepEqual([answers.length, h.delays.filter(delay => delay === 1000).length], [4, 4], 'there are five tries, one second apart');
}
// A reload between the two tasks of a batch.
const plugins = server => server.tasks.filter(task => task.cmd.startsWith('multiplugin install'));
for (const [when, stop] of [
	['before the second task is prepared', () => {}],
	['while the server is asked for conflicts', h => { h.ctx.$.getJSON = () => ({done() { return this; }, fail() { return this; }}); h.flush(); }],
	['before it is created', h => { h.ctx.$.post = (url, request) => ({done() { return this; }, fail() { return this; }}); h.flush(); }],
	['before its id is known', h => { h.reply = () => {}; h.flush(); }],
]) for (const minimized of [true, false]) for (const tabs of [null, Object.assign([], {sent: []})]) {
	const name = `${when}, ${minimized ? 'minimized' : 'in its window'}${tabs ? ', with other tabs' : ''}`;
	const storage = {}, before = openPage(storage);
	const docker = startInstall(before);
	if (minimized) before.minimize();
	before.server.tasks[0].status = 'done';
	if (!minimized) {
		before.ctx.caTaskRecord(docker.id).inWindow = true;
		before.ctx.foregroundTaskId = null;
		before.ctx.fireTaskCallback(before.ctx.taskById(docker.id));
		before.server.tasks.shift();
	} else before.update();
	const open = before.ctx.openPlugin;
	if (!minimized && when === 'before it is created') before.ctx.openPlugin = () => {};
	stop(before);
	assert.ok(before.unload, `${name}: the browser asks before the page is left`);
	const after = openPage(storage, before.server, tabs);
	after.update();
	after.flush();
	if (when === 'before it is created') {
		assert.deepEqual([plugins(after.server).length, after.toasts.length, after.ctx.caTasks.length], [0, 1, 0], `${name}: nobody knows whether it ran, so it is not started again and the user is told`);
		assert.match(after.toasts[0], /^ERROR Installing: one, two/, `${name}: the message names what to check`);
		continue;
	}
	if (when === 'while the server is asked for conflicts') assert.ok(!after.log.some(line => line.startsWith('saveMultiPluginPending')), `${name}: the step before that is not repeated`);
	assert.equal(plugins(after.server).length, 1, `${name}: the plugins are installed once`);
	const second = plugins(after.server)[0];
	assert.equal(after.ctx.caTaskRecord(second.id).func, 'verifyMultiInstall', `${name}: and are followed up`);
	after.missing = ['one.plg'];
	after.end(second.id);
	assert.ok(after.toasts.includes('ERROR Some applications did not install'), `${name}: up to the last check`);
	assert.deepEqual([after.ctx.caTasks.length, after.unload, Object.keys(storage).length], [0, null, 0], `${name}: nothing is left`);
}
{
	const tabs = Object.assign([], {sent: []});
	const storage = {}, a = openPage(storage, undefined, tabs);
	const docker = startInstall(a);
	a.minimize();
	a.server.tasks[0].status = 'done';
	a.update();
	const b = openPage({...storage}, a.server, tabs);
	b.update();
	while (tabs.sent.length) tabs.sent.shift()();
	b.flush();
	assert.deepEqual([b.ctx.caTasks.length, plugins(a.server).length], [0, 0], 'a tab that is duplicated between the two tasks leaves them alone');
	a.flush();
	assert.equal(plugins(a.server).length, 1, 'and the first tab goes on');
}
// None of these may go on after a reload: the first task of a batch was stopped, or the second one was refused.
const batches = {
	install: h => startInstall(h),
	update: h => h.start('Docker', 'update_container plex', 'Updating plex', '', 'multiUpdatePlugins', 0, 0, {batch: {update: 'one.plg*'}, next: 'multiplugin update one.plg*'}),
	uninstall: h => h.start('Docker', 'uninstallDocker.php old nchan', 'Uninstalling old', encodeURIComponent(JSON.stringify({docker: ['old'], plugins: ['one.plg']})), 'multiUninstallPlugins', 0, 0, {next: 'multiplugin remove one.plg'}),
};
const followed = server => server.tasks.filter(task => task.cmd.startsWith('multiplugin'));
for (const [kind, start] of Object.entries(batches)) for (const how of ['stopped', 'refused', 'neither']) {
	const storage = {}, before = openPage(storage);
	const docker = start(before);
	Object.assign(before.server.tasks[0], {status: how === 'stopped' ? 'error' : 'done'}, how === 'stopped' ? {abort_requested: 5} : {});
	before.ctx.taskList = before.server.tasks.map(task => ({...task}));
	before.ctx.caTaskRecord(docker.id).inWindow = true;
	before.ctx.foregroundTaskId = null;
	before.missing = ['old'];
	before.ctx.fireTaskCallback(before.ctx.taskById(docker.id));
	before.server.tasks.shift();
	if (how === 'refused') {
		before.server.tasks.push({id: 'other', type: 'plugins', cmd: 'plugin update one.plg', title: 'Other page', status: 'running', created: 50});
		before.flush();
		assert.equal(before.dialogs.length, 1, `${kind}: the plugins are refused`);
		const cleared = () => before.log.filter(line => line.startsWith('clearMultiPluginPending'));
		assert.deepEqual(cleared(), kind === 'install' ? ['clearMultiPluginPending https://a/two.plg'] : [], `${kind}: plugins that no other task needs lose their mark before the dialog is closed`);
		before.server.tasks.pop();
	}
	const after = openPage(storage, before.server);
	if (how === 'refused') {
		before.answer();
		assert.equal(before.log.filter(line => line.startsWith('clearMultiPluginPending')).length, kind === 'install' ? 1 : 0, `${kind}: closing the dialog does not clear them again`);
		assert.ok(before.log.includes('menu'), `${kind}: but it does refresh the page`);
	}
	after.missing = ['old'];
	after.update();
	after.flush();
	assert.equal(followed(after.server).length, how === 'neither' ? 1 : 0, `${kind}: a batch that was ${how === 'neither' ? 'not stopped goes' : how + ' does not go'} on after a reload`);
}
{
	const h = openPage();
	const docker = startInstall(h);
	h.minimize();
	h.start('Plugin', 'plugin update one.plg', 'Updating one', '', 'actionCentre');
	assert.equal(h.dialogs.length, 1, 'a plugin of the batch is refused');
	h.end(docker.id);
	assert.equal(plugins(h.server).length, 1, 'the batch goes on while that dialog is still open');
}
for (const [what, old, expected] of [['an older task with the same command', {created: 0}, 0], ['the second task', {created: 9}, 1]]) {
	const storage = {}, before = openPage(storage);
	const docker = startInstall(before);
	before.minimize();
	before.server.tasks[0].status = 'done';
	before.update();
	before.ctx.$.post = () => ({done() { return this; }, fail() { return this; }});
	before.flush();
	before.server.tasks.push({id: 'x9', type: 'plugins', cmd: before.ctx.caTasks[0].cmd, title: 'x', status: 'done', ...old});
	const tabs = Object.assign([], {sent: []});
	const after = openPage(storage, before.server, tabs);
	after.update();
	after.flush();
	assert.equal(after.toasts.filter(toast => toast.includes('finished')).length, expected, `${what} is ${expected ? 'found' : 'not taken for the second task'} after a reload`);
	assert.equal(Boolean(after.ctx.caOwnTasks.x9), Boolean(expected), `${what}: other tabs ${expected ? 'leave it to this one' : 'are not told anything'}`);
}
for (const order of ['ab', 'ba']) {
	const tabs = Object.assign([], {sent: []});
	const storage = {}, before = openPage(storage);
	startInstall(before);
	before.minimize();
	before.server.tasks[0].status = 'done';
	before.update();
	const a = openPage({...storage}, before.server, tabs), b = openPage({...storage}, before.server, tabs);
	a.ctx.caTaskTab = '0.1'; b.ctx.caTaskTab = '0.2';
	for (const name of order) ({a, b})[name].update();
	while (tabs.sent.length) tabs.sent.shift()();
	a.flush(); b.flush();
	assert.deepEqual([a.ctx.caTasks.length, b.ctx.caTasks.length, plugins(before.server).length], [1, 0, 1], `two tabs that both restore between the tasks start the second one once (${order})`);
}
// The page does not have the task of another page in its own list yet. The server does.
for (const reload of [false, true]) {
	const storage = {}, before = openPage(storage);
	startInstall(before);
	before.minimize();
	before.server.tasks[0].status = 'done';
	before.update();
	let h = before;
	if (reload) {
		before.ctx.$.post = () => ({done() { return this; }, fail() { return this; }});
		before.flush();
		h = openPage(storage, before.server);
		h.update();
	}
	before.server.tasks.push({id: 'other', type: 'plugins', cmd: 'plugin update one.plg', title: 'Other page', status: 'running', created: 50});
	h.flush();
	assert.deepEqual(h.log.filter(line => line.startsWith('clearMultiPluginPending')), ['clearMultiPluginPending https://a/two.plg'], `the plugin of another page keeps its mark when a minimized batch ${reload ? 'is not found after a reload' : 'is refused'}`);
	assert.equal(plugins(h.server).length, 0, 'and the batch does not go on');
}
{
	const h = openPage();
	startInstall(h);
	h.minimize();
	h.server.tasks.push({id: 'other', type: 'plugins', cmd: 'plugin update one.plg', title: 'Other page', status: 'running', created: 50});
	Object.assign(h.server.tasks[0], {status: 'error', abort_requested: 5});
	h.update();
	h.flush();
	assert.deepEqual(h.log.filter(line => line.startsWith('clearMultiPluginPending')), ['clearMultiPluginPending https://a/two.plg'], 'the plugin of another page keeps its mark when a batch is stopped');
}
// Leaving the page can end the request for the list. The page that is on its way out must not send the task then.
for (const leaves of [true, false]) {
	const storage = {}, h = openPage(storage);
	startInstall(h);
	h.minimize();
	h.server.tasks[0].status = 'done';
	h.update();
	const list = h.ctx.$.getJSON;
	h.ctx.$.getJSON = () => ({done() { return this; }, fail(fn) { fn(); return this; }});
	while (h.timers.length && h.delays.at(-1) !== 1000) h.timers.shift()();
	assert.deepEqual([plugins(h.server).length, JSON.parse(storage.ca_tasks)[0].sent], [0, false], 'nothing is sent right after the list could not be read');
	h.ctx.$.getJSON = list;
	const page = leaves ? openPage(storage, h.server) : h;
	if (leaves) page.update();
	page.flush();
	assert.equal(plugins(h.server).length, 1, `the plugins are installed once ${leaves ? 'after the reload' : 'when the page stays'}`);
}
// An old copy of the records, from before the second task was sent.
for (const [what, late] of [['the second task is over but still in the list', false], ['the first tab was reloaded and still follows it', true]]) {
	const tabs = late ? Object.assign([], {sent: []}) : null;
	const storage = {}, a = openPage(storage, undefined, tabs);
	startInstall(a);
	a.minimize();
	a.server.tasks[0].status = 'done';
	a.update();
	const list = a.ctx.$.getJSON;
	a.ctx.$.getJSON = () => ({done() { return this; }, fail() { return this; }});
	a.flush();
	const old = {...storage};
	const first = late ? openPage(storage, a.server, tabs) : openPage(storage, a.server);
	if (late) tabs.splice(tabs.indexOf(tabs[0]), 1);
	first.update();
	first.flush();
	assert.equal(plugins(a.server).length, 1, `${what}: the second task runs`);
	const reloaded = late ? openPage(storage, a.server, tabs) : null;
	if (late) { tabs.splice(0, 1); reloaded.update(); reloaded.flush(); }
	const id = plugins(a.server)[0].id;
	if (late) a.server.tasks = [];
	else plugins(a.server)[0].status = 'done';
	const copy = openPage(old, a.server, tabs);
	copy.update();
	while (tabs && tabs.sent.length) tabs.sent.shift()();
	copy.flush();
	assert.deepEqual([plugins(a.server).filter(task => task.id !== id).length, copy.ctx.caTasks.length], [0, 0], `${what}: an old copy does not start it again`);
	assert.equal(copy.toasts.length, late ? 0 : 1, `${what}: ${late ? 'and says nothing' : 'and the user is told to check'}`);
}
// The conflict check after such a reload still counts, and what another tab has started in the meantime is not taken over.
{
	const storage = {}, before = openPage(storage);
	startInstall(before);
	before.minimize();
	before.server.tasks[0].status = 'done';
	before.update();
	before.ctx.$.getJSON = () => ({done() { return this; }, fail() { return this; }});
	before.flush();
	before.server.tasks.push({id: 'other', type: 'plugins', cmd: before.ctx.caTasks[0].cmd, title: 'Other tab', status: 'running', created: 50});
	const after = openPage(storage, before.server);
	after.update();
	after.flush();
	assert.deepEqual([plugins(after.server).length, after.ctx.caTasks.length, Boolean(after.ctx.caOwnTasks.other)], [1, 0, false], 'a batch that was not sent is refused after a reload when another tab has the same one');
	assert.deepEqual(after.toasts, ['ERROR Installing: one, two'], 'and the user is told');
}
for (const leaves of [true, false]) {
	const storage = {}, h = openPage(storage);
	const docker = startInstall(h);
	h.minimize();
	h.server.tasks[0].status = 'done';
	h.update();
	const reply = h.reply;
	h.reply = (query, data) => reply(query, data, {status: 0});
	while (h.timers.length && !plugins(h.server).length) h.timers.shift()();
	assert.equal(h.delays.at(-1), 1000, 'a failed request is not handled at once, because the page can be on its way out');
	if (!leaves) {
		h.flush();
		assert.deepEqual([h.toasts.at(-1), h.ctx.caTasks.length], ['ERROR Installing: one, two (no log)', 0], 'a request that failed is reported');
		continue;
	}
	const after = openPage(storage, h.server);
	after.update();
	after.flush();
	assert.equal(after.ctx.caTasks.length, 1, 'a request that ended because the page was left does not lose the second task');
	assert.equal(plugins(after.server).length, 1, 'which runs once');
}
{
	const storage = {}, before = openPage(storage);
	const task = before.start('Plugin', 'plugin update one.plg', 'Update Plugin', '', 'actionCentre');
	before.server.tasks[0].status = 'done';
	before.ctx.taskById(task.id).status = 'done';
	before.ctx.caTaskRecord(task.id).inWindow = true;
	before.ctx.foregroundTaskId = null;
	before.ctx.fireTaskCallback(before.ctx.taskById(task.id));
	before.server.tasks.shift();
	const after = openPage(storage, before.server);
	after.update();
	after.flush();
	assert.deepEqual([after.server.tasks.length, after.ctx.caTasks.length, after.toasts], [0, 0, []], 'a single task that has ended does not start again after a reload, and nothing is said about it');
}
{
	const storage = {}, before = openPage(storage);
	startInstall(before);
	before.minimize();
	before.server.tasks[0].status = 'done';
	before.update();
	const after = openPage(storage, before.server);
	const list = after.ctx.$.getJSON;
	let failures = 1;
	after.ctx.$.getJSON = (...args) => failures-- > 0 ? {done() { return this; }, fail(fn) { fn(); return this; }} : list(...args);
	after.update();
	after.flush();
	assert.equal(plugins(after.server).length, 1, 'a failed request for the list is tried again');
}
// Titles.
{
	const title = openPage().ctx.caTaskTitle;
	for (const [action, type, cmd, expected] of [
		['Installing', 'docker', 'update_container a*b*c*d*e*f*g*h*i*j*k*l', 'Installing: a, b, c, d, e, f, g, h, i, j (and 2 more)'],
		['Installing', 'docker', 'update_container a*b*c*d*e*f*g*h*i*j', 'Installing: a, b, c, d, e, f, g, h, i, j'],
		['Updating', 'docker', 'update_container plex', 'Updating: plex'],
		['Installing', 'plugins', 'multiplugin install https://a/one.plg*https://a/two.plg*', 'Installing: one, two'],
		['Installing', 'plugins', 'plugin install https://proxy/https://a/one.plg', 'Installing: one'],
		['Uninstalling', 'plugins', 'multiplugin remove one.plg*nl_NL', 'Uninstalling: one, nl_NL'],
		['Uninstalling', 'plugins', 'multiplugin remove nl_NL', 'Uninstalling: nl_NL'],
		['Installing', 'plugins', 'plugin check', 'old title'],
	]) assert.equal(title(action, type, cmd, 'old title'), expected, `the title of "${cmd}"`);
}

// Two tabs.
{
	const a = openPage(), b = openPage({}, a.server);
	const docker = startInstall(a);
	a.minimize();
	b.update();
	b.start('Plugin', 'plugin remove two.plg', 'Uninstalling two', '', 'postUninstallPlugin');
	assert.equal(a.server.tasks.length, 1, 'a plugin that a batch of another tab still has to install is refused');
	assert.ok(b.dialogs[0].text.includes('Install Application (another tab)'), 'the message says that the task is from another tab');
	b.answer();
	const other = b.start('Docker', 'update_container sonarr', 'Updating sonarr', '', 'refreshDisplay');
	b.minimize();
	a.update();
	assert.equal(b.ctx.caTaskLabel(docker), 'Install Application (another tab)', 'a task of the other tab is marked');
	assert.equal(b.ctx.caTaskLabel(docker, true), 'Another tab: Install Application', 'the narrow list says so first');
	assert.equal(b.ctx.caTaskLabel(other), 'Updating sonarr', 'a task of this tab is not');
	assert.equal(b.ctx.caTaskLabel({id: 'os', func: 'loadlist', title: 'Updating all Containers'}), 'Updating all Containers', 'a task of a page of Unraid is not');
	a.end(docker.id);
	b.log.length = 0;
	b.update();
	b.flush();
	assert.deepEqual([b.toasts, b.log], [[], []], 'the end of a task is only handled in the tab that started it');
	assert.equal(a.toasts.length, 1, 'that tab does tell the user');
	assert.equal(a.server.tasks.filter(task => task.cmd.startsWith('multiplugin install')).length, 1, 'and it goes on with the batch once');
}
for (const reload of [false, true]) {
	const tabs = Object.assign([], {sent: []});
	const deliver = () => { while (tabs.sent.length) tabs.sent.shift()(); };
	const storage = {}, a = openPage(storage, undefined, tabs);
	const docker = startInstall(a);
	a.minimize();
	if (reload) tabs.length = 0;
	const b = openPage(reload ? storage : {...storage}, a.server, tabs);
	b.update();
	deliver();
	assert.equal(b.ctx.caTasks.length, reload ? 1 : 0, reload ? 'a reloaded tab keeps its tasks' : 'a duplicated tab leaves the tasks to the first tab');
	if (reload) continue;
	assert.equal(b.ctx.caTaskLabel(docker), 'Install Application (another tab)', 'and shows them as from another tab');
	assert.equal(b.unload, null, 'and can be closed without a question');
	assert.equal(a.ctx.caTasks.length, 1, 'the first tab keeps them');
	a.end(docker.id);
	b.update();
	b.flush();
	assert.equal(a.server.tasks.filter(task => task.cmd.startsWith('multiplugin install')).length, 1, 'the plugins are installed once');
	assert.deepEqual(b.toasts, [], 'the duplicated tab says nothing');
}
// A task that Unraid calls done although something in it failed.
{
	const h = openPage();
	h.logFailed = true;
	const task = h.start('Docker', 'update_container plex*sonarr', 'Updating two', '', 'actionCentre');
	h.minimize();
	h.end(task.id);
	assert.deepEqual([h.toasts, h.dismissed], [['ERROR Updating two failed'], [task.id]], 'a failure that is only in the log is reported as one');
}

// A task that ends while the window of another one opens.
{
	const h = openPage();
	const first = h.start('Docker', 'update_container plex', 'Updating plex', '', 'actionCentre');
	h.minimize();
	assert.equal(h.ctx.caTaskWindowOpen(), false, 'a minimized task has no window');
	h.ctx.ca_openPlugin('plugin update two.plg', 'Updating two', '', 'actionCentre');
	assert.equal(h.ctx.caTaskWindowOpen(), true, 'a task that is about to start counts as a window');
	h.log.length = 0;
	h.server.tasks.find(task => task.id === first.id).status = 'done';
	h.update();
	assert.deepEqual(h.log, ['menu'], 'the page is not loaded again while the next window opens');
	h.flush();
	assert.equal(h.ctx.caTaskWindowOpen(), true, 'an open window counts');
	h.minimize();
	assert.equal(h.ctx.caTaskWindowOpen(), false, 'nothing is left of that once the window is minimized');
	h.ctx.ca_openPlugin('plugin remove two.plg', 'Uninstalling two', '', 'postUninstallPlugin');
	h.flush();
	assert.equal(h.dialogs.length, 1, 'a task that shares a plugin is refused');
	assert.equal(h.ctx.caTaskWindowOpen(), false, 'and no longer counts as starting');
	assert.ok(/if \( ! caTaskWindowOpen\(\) \) myCloseAlert\(true\);\n}/.test(page), 'a refresh that was already loading does not close that window');
}

// The banner updates CA without a record.
{
	const h = openPage();
	h.ctx.openPlugin('plugin update community.applications.plg', 'Update CA', '', 'refresh');
	assert.ok(h.minimizeRemoved, 'a task that CA does not keep track of cannot be minimized');
	const other = openPage();
	other.start('Plugin', 'plugin update one.plg', 'Updating one', '', 'actionCentre');
	assert.ok(!other.minimizeRemoved, 'a task of CA can');
}

// Stopping the containers stops the plugins that would follow, also in the window.
for (const [callback, batch, next] of [['installMultiPlugins', install(), 'multiplugin install https://a/one.plg'], ['multiUpdatePlugins', {update: '/x/three.plg*'}, 'multiplugin update /x/three.plg*']]) {
	for (const stop of [true, false]) {
		const h = openPage();
		const docker = h.start('Docker', 'update_container plex', 'Containers', '', callback, 0, 0, {batch, next});
		Object.assign(h.server.tasks[0], {status: 'error', ...(stop ? {abort_requested: 5} : {})});
		h.update();
		assert.equal(h.ctx.caCarriesOnAfterError(), ! stop && callback === 'installMultiPlugins', `${callback}: a ${stop ? 'stopped' : 'failed'} task ${stop || callback !== 'installMultiPlugins' ? 'keeps' : 'closes'} its window`);
		h.close(docker.id);
		assert.equal(h.created.id !== docker.id, ! stop, `${callback}: the plugins ${stop ? 'do not follow a stopped' : 'follow a failed'} task`);
		if (stop) assert.equal(h.ctx.caTasks.length, 0, 'nothing is left of the batch');
	}
}

// The window of a task that is over is replaced before it closes.
{
	const h = openPage();
	const docker = startInstall(h);
	h.minimize();
	const other = h.start('Docker', 'update_container sonarr', 'Updating sonarr', '', 'refreshDisplay');
	h.minimize();
	h.ctx.foregroundTask(docker.id);
	h.server.tasks[0].status = 'done';
	h.server.tasks[1].status = 'running';
	h.update();
	h.ctx.caTaskEndedInWindow();
	h.ctx.foregroundTask(other.id);
	h.flush();
	assert.equal(h.server.tasks.filter(task => task.cmd.startsWith('multiplugin install')).length, 1, 'the plugins follow although the window of the containers never closed');
	assert.equal(h.ctx.foregroundTaskId, other.id, 'and the other window stays open');
}

// The log of a task that is already over cannot be read.
{
	const h = openPage();
	const docker = startInstall(h);
	h.server.tasks[0].status = 'done';
	h.update();
	h.reply('?action=log&id=' + docker.id, undefined, {status: 503});
	assert.ok(!h.body.has('ca_done_override'), 'its window has a button');
	h.ctx.foregroundTaskId = null;
	h.ctx.fireTaskCallback(h.ctx.taskById(docker.id));
	h.flush();
	assert.equal(h.created.type, 'plugins', 'the plugins still follow when that button is clicked');
}

// Tabs that restore the same tasks.
for (const order of ['ab', 'ba']) {
	const tabs = Object.assign([], {sent: []});
	const deliver = () => { while (tabs.sent.length) tabs.sent.shift()(); };
	const storage = {}, old = openPage(storage);
	const docker = startInstall(old);
	old.minimize();
	const a = openPage({...storage}, old.server, tabs), b = openPage({...storage}, old.server, tabs);
	a.ctx.caTaskTab = '0.1'; b.ctx.caTaskTab = '0.2';
	for (const name of order) ({a, b})[name].update();
	deliver();
	assert.deepEqual([a.ctx.caTasks.length, b.ctx.caTasks.length], [1, 0], `one of two tabs that restore together keeps the task (${order})`);
	a.flush(); b.flush();
	a.end(docker.id); b.update(); b.flush();
	assert.equal(old.server.tasks.filter(task => task.cmd.startsWith('multiplugin install')).length, 1, 'and the plugins follow once');
}
{
	const tabs = Object.assign([], {sent: []});
	const deliver = () => { while (tabs.sent.length) tabs.sent.shift()(); };
	const storage = {}, a = openPage(storage, undefined, tabs);
	a.logSaved = false;
	const docker = startInstall(a);
	a.minimize();
	const copy = {...storage};
	a.end(docker.id);
	a.end(a.created.id);
	const b = openPage(copy, a.server, tabs);
	b.update();
	assert.deepEqual([b.toasts, a.server.tasks.length], [[], 2], 'a duplicated tab waits for an answer before it handles a task that is over');
	deliver();
	b.flush();
	assert.deepEqual([b.toasts.length, a.server.tasks.filter(task => task.cmd.startsWith('multiplugin install')).length], [0, 1], 'it leaves a batch that the first tab has finished alone');
}

{
	const tabs = Object.assign([], {sent: []});
	const deliver = () => { while (tabs.sent.length) tabs.sent.shift()(); };
	const storage = {}, old = openPage(storage);
	const docker = startInstall(old);
	old.minimize();
	const late = openPage({...storage}, old.server, tabs);
	late.ctx.caTaskTab = '0.2';
	late.update();
	deliver();
	const first = openPage({...storage}, old.server, tabs);
	first.ctx.caTaskTab = '0.1';
	first.update();
	deliver();
	assert.deepEqual([first.ctx.caTasks.length, late.ctx.caTasks.length], [1, 0], 'a tab that asked before the other one was open still leaves the task');
	first.flush(); late.flush();
	old.server.tasks.find(task => task.id === docker.id).status = 'done';
}
{
	const tabs = Object.assign([], {sent: []});
	const storage = {}, before = openPage(storage);
	const task = before.start('Plugin', 'plugin update one.plg', 'Updating one', '', 'actionCentre');
	before.minimize();
	before.server.tasks[0].status = 'done';
	const after = openPage(storage, before.server, tabs);
	after.update();
	assert.deepEqual(after.toasts, [], 'a reloaded tab first waits for an answer');
	after.flush();
	assert.deepEqual([after.toasts, after.dismissed], [['Updating one finished'], [task.id]], 'and then handles the task by itself, without another update of the list');
}

{
	const h = openPage();
	h.ctx.data.sidebarapppath = '/plex';
	const task = h.start('Plugin', 'plugin update one.plg', 'Update Plugin', '', 'actionCentre');
	h.minimize();
	h.sidebar = h.ctx.caSidebarIsApp = true;
	h.end(task.id);
	assert.deepEqual(h.log, ['page: actionCentre'], 'the page is refreshed when the sidebar still shows the app it was started from');
}

// The user opens the window of another task just after the window of an ended one has closed.
{
	const h = openPage();
	const minimized = h.start('Docker', 'update_container sonarr', 'Updating sonarr', '', 'actionCentre');
	h.minimize();
	const task = h.start('Plugin', 'multiplugin install one.plg*', 'Installing one', '', 'verifyMultiInstall', 0, 0, {batch: {expected: {docker: [], plugin: ['one.plg']}}});
	const ask = h.ctx.post;
	let answer;
	h.ctx.post = (options, callback) => { answer = () => ask(options, callback); return {fail() {}}; };
	h.missing = ['one.plg'];
	h.server.tasks.find(other => other.id === task.id).status = 'done';
	h.update();
	h.close(task.id);
	h.ctx.foregroundTask(minimized.id);
	h.searchable = false;
	answer();
	assert.equal(h.searchable, true, 'the search works again');
	assert.deepEqual([h.dialogs, h.toasts], [[], ['ERROR Some applications did not install']], 'a late answer does not replace that window, but says so in a message');
	assert.equal(h.ctx.foregroundTaskId, minimized.id, 'which stays open');
	h.ctx.caTaskStarting = true;
	h.ctx.foregroundTaskId = null;
	assert.equal(h.ctx.caTaskMayRefresh({minimized: false}), false, 'a task that is about to open its window counts too');
}
{
	const h = openPage();
	const docker = h.start('Docker', 'update_container plex', 'Updating plex', '', 'actionCentre');
	h.minimize();
	const other = h.start('Plugin', 'plugin update one.plg', 'Updating one', '', 'actionCentre');
	h.minimize();
	h.ctx.ca_openDocker('update_container plex', 'Updating plex', '', 'actionCentre');
	h.ctx.foregroundTask(other.id);
	h.flush();
	assert.deepEqual([h.dialogs.length, h.toasts], [0, ['ERROR Updating plex (no log)']], 'a refusal does not replace the window of another task either');
	assert.equal(h.ctx.caTaskStarting, false, 'and the refused task no longer counts as starting');
	assert.equal(docker.status, 'running', 'the first task goes on');
}
for (const own of [true, false]) {
	const h = openPage();
	h.start('Docker', 'update_container plex', 'Updating plex', '', 'actionCentre');
	h.minimize();
	const other = h.start('Plugin', 'plugin update one.plg', 'Updating one', '', 'actionCentre');
	h.minimize();
	if (!own) h.ctx.caTasks.splice(1, 1);
	const list = h.ctx.$.getJSON;
	let answer;
	h.ctx.$.getJSON = (...args) => ({done(fn) { answer = () => list(...args).done(fn); return {fail() {}}; }});
	h.ctx.overrideSweetAlertConfirm();
	h.ctx.ca_openDocker('update_container plex', 'Updating plex', '', 'actionCentre');
	h.flush();
	h.ctx.foregroundTask(other.id);
	answer();
	assert.deepEqual([h.toasts, h.dialogs.length], [['ERROR Updating plex (no log)'], 0], 'the task is refused while the window of another task is open');
	assert.equal(h.body.has('ca_done_override'), own, own ? 'a window of CA still closes itself' : 'the window of a task from another page keeps its button');
}
{
	const h = openPage();
	const docker = startInstall(h);
	h.minimize();
	h.ctx.caTaskStarting = true;
	h.end(docker.id);
	assert.notEqual(h.created.id, docker.id, 'the plugins of a minimized batch start');
	assert.equal(h.ctx.caTaskStarting, true, 'which does not count as the start of a task with a window');
}

// A stopped bulk uninstall explains that the plugins were left alone.
{
	const h = openPage();
	const batch = encodeURIComponent(JSON.stringify({docker: ['old'], plugins: ['one.plg']}));
	const docker = h.start('Docker', 'uninstallDocker.php old nchan', 'Uninstalling old', batch, 'multiUninstallPlugins', 0, 0, {next: 'multiplugin remove one.plg'});
	Object.assign(h.server.tasks[0], {status: 'error', abort_requested: 5, created: 1});
	h.update();
	h.close(docker.id);
	assert.deepEqual(h.dialogs.map(dialog => dialog.title), ['Plugins not uninstalled'], 'the window of a stopped bulk uninstall is followed by an explanation');
	assert.equal(h.created.id, docker.id, 'and no plugin is uninstalled');
}

// The containers finished and were dismissed while CA was closed.
{
	const storage = {}, before = openPage(storage);
	startInstall(before);
	before.minimize();
	before.server.tasks.length = 0;
	const after = openPage(storage, before.server);
	after.update();
	after.flush();
	assert.deepEqual(after.toasts, ['ERROR Install Application'], 'the user is told that the plugins did not follow');
	assert.equal(after.ctx.caTasks.length, 0, 'and the batch is over');
}

// Before Unraid 7.4 there is no task system, and all of this stays away.
{
	const used = [];
	const old = {
		console, String, tr: text => text, sprintf: () => assert.fail('no title is made'), window: {}, caTaskStartDelay: 500,
		donePending: true, BroadcastChannel: class { constructor() { used.push('channel'); } },
		caSessGet() { used.push('storage'); }, caSessSet() { used.push('storage'); }, caSessRemove() { used.push('storage'); },
		openPlugin: (...args) => used.push(['plugin', ...args]), openDocker: (...args) => used.push(['docker', ...args]),
		setTimeout: fn => fn(), $: Object.assign(what => typeof what === 'function' ? what() : {
			removeClass(name) { used.push('remove ' + name); }, addClass(name) { used.push('add ' + name); }, on() { used.push('listener'); }, off() { used.push('listener'); },
		}, {trim: text => String(text).trim(), getJSON() { used.push('request'); }, post() { used.push('request'); }}),
	};
	vm.createContext(old);
	vm.runInContext(tasksSource + tasksReady + '\n' + steps, old);
	assert.deepEqual(used, [], 'loading the page does nothing before Unraid 7.4');
	assert.equal(old.caTaskTitle('Updating', 'docker', 'update_container plex', 'Update Application'), 'Update Application', 'the title is the old one');
	old.caCheckTaskConflict(['docker:plex'], null, () => used.push('allowed'), () => used.push('denied'));
	old.ca_openDocker('update_container plex', 'Update Application', '', 'refreshDisplay', 0, 0, {batch: {}, next: 'multiplugin update one.plg'});
	old.ca_openPlugin('plugin install https://a/one.plg', 'Install Plugin', '', 'verifyMultiInstall');
	assert.deepEqual(used, ['allowed', 'remove caChangesOpen', ['docker', 'update_container plex', 'Update Application', '', 'refreshDisplay', 0, 0],
		'remove caChangesOpen', ['plugin', 'downloadPlugin plugin install https://a/one.plg', 'Install Plugin', '', 'verifyMultiInstall', 0, 0]], 'a task starts as it always did, without a check or a record');
	assert.equal(old.caTasks.length, 0, 'nothing is kept about it');
}
console.log('PASS: minimized tasks report their end, leave other views alone and never share an app');
